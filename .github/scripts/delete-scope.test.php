<?php
// What a delete can reach: appdataCleanupNgZfsDestroy() with a fake zfs first on PATH, nested mounts, and datasets.
// It writes /dev/log and folders under /mnt, so it runs only in a throwaway container: docker run ... php:8.2-cli
require __DIR__ . "/throwaway-container.php";
acngTestRefuseUnlessThrowaway(array("/dev/log", "/mnt"));
$helpers = $argv[1] ?? __DIR__ . "/../../source/appdata.cleanup.ng/usr/local/emhttp/plugins/appdata.cleanup.ng/include/helpers.php";
require $helpers;

$bin = sys_get_temp_dir() . "/acng-zfs-" . getmypid();
@mkdir($bin);
$log = "$bin/destroys.log";
file_put_contents("$bin/zfs", <<<'SH'
#!/bin/sh
for last in "$@"; do :; done
case "$1 $2" in
  "destroy -nvp")
    [ -n "$FAKE_DEPENDENTS" ] && { echo "cannot destroy '$last': filesystem has children"; exit 1; }
    exit 0 ;;
  "list -H")
    [ "$FAKE_LIST_FAIL" = 1 ] && exit 1
    printf '%b' "$FAKE_LIST"
    exit 0 ;;
  destroy*)
    echo "$*" >> "$FAKE_LOG"
    exit 0 ;;
esac
exit 2
SH);
chmod("$bin/zfs", 0755);
putenv("PATH=$bin:" . getenv("PATH"));
putenv("FAKE_LOG=$log");

$fail = 0;
function check($name, $ok, $detail = "") {
  global $fail;
  if ( ! $ok ) { $fail++; echo "FAIL: $name $detail\n"; }
}
// name => [has dependents, `zfs list -r` rows, list fails, expect destroyed with, refusal text]
$self = "cache/appdata/app\tfilesystem\tyes\t/mnt/cache/appdata/app\n";
$cases = array(
  "no dependents"            => array("", $self, 0, "destroy cache/appdata/app", ""),
  "snapshots only"           => array("1", $self, 0, "destroy -r cache/appdata/app", ""),
  "child inside the folder"  => array("1", $self . "cache/appdata/app/db\tfilesystem\tyes\t/mnt/cache/appdata/app/db\n", 0, "destroy -r cache/appdata/app", ""),
  "child under another pool" => array("1", $self . "cache/appdata/app/db\tfilesystem\tyes\t/mnt/backup/appdata/app/db\n", 0, "", "cache/appdata/app/db (mounted at /mnt/backup/appdata/app/db)"),
  "malformed child row"      => array("1", $self . "cache/appdata/app/db\tfilesystem\n", 0, "", "could not be checked"),
  "child renamed with -u"    => array("1", $self . "cache/appdata/app/db\tfilesystem\tyes\t/mnt/cache/appdata/app/db\n", 0, "", "cache/appdata/app/db (mounted at /mnt/disk1/db)",
    array("cache/appdata/app" => "/mnt/cache/appdata/app", "cache/appdata/app/db" => "/mnt/disk1/db")),
  "parent not mounted now"   => array("1", $self, 0, "", "could not be checked", array()),
  "child mounted elsewhere"  => array("1", $self . "cache/appdata/app/db\tfilesystem\tyes\t/mnt/disk1/db\n", 0, "", "cache/appdata/app/db (mounted at /mnt/disk1/db)"),
  "child at a path with a newline" => array("1", $self . "cache/appdata/app/db\tfilesystem\tyes\t/mnt/disk1/db\n", 0, "", "cache/appdata/app/db (mounted at /mnt/disk1/x\nforged: line)",
    array("cache/appdata/app" => "/mnt/cache/appdata/app", "cache/appdata/app/db" => "/mnt/disk1/x\nforged: line")),
  "child not mounted"        => array("1", $self . "cache/appdata/app/old\tfilesystem\tno\tnone\n", 0, "", "cache/appdata/app/old (not mounted)"),
  "child volume"             => array("1", $self . "cache/appdata/app/vm\tvolume\t-\t-\n", 0, "", "cache/appdata/app/vm (a volume)"),
  "listing fails"            => array("1", "", 1, "", "could not be checked"),
  "dataset itself unmounted" => array("1", "cache/appdata/app\tfilesystem\tno\t/mnt/cache/appdata/app\n", 0, "", "could not be checked"),
);
foreach ( $cases as $name => $case ) {
  list($dependents, $list, $listFail, $destroyed, $refusal) = $case;
  @unlink($log);
  putenv("FAKE_DEPENDENTS=$dependents");
  putenv("FAKE_LIST=" . str_replace(array("\t", "\n"), array('\t', '\n'), $list));
  putenv("FAKE_LIST_FAIL=$listFail");
  // the live mount table: each mounted filesystem row where its mountpoint says, unless the case says otherwise
  $mounted = $case[5] ?? null;
  if ( $mounted === null ) {
    $mounted = array();
    foreach ( explode("\n", trim($list)) as $row ) {
      $f = explode("\t", $row);
      if ( count($f) === 4 && $f[1] === "filesystem" && $f[2] === "yes" && $f[3][0] === "/" ) $mounted[$f[0]] = $f[3];
    }
  }
  $mi = "$bin/live-mountinfo";
  $n = 40;
  file_put_contents($mi, "36 25 0:30 / / rw - ext4 /dev/root rw\n");
  foreach ( $mounted as $ds => $at ) file_put_contents($mi, ($n++) . " 36 0:$n / " . str_replace(array(" ", "\n"), array("\\040", "\\012"), $at) . " rw - zfs " . str_replace(" ", "\\040", $ds) . " rw\n", FILE_APPEND);
  $r = appdataCleanupNgZfsDestroy("cache/appdata/app", $mi);
  if ( $name === "child at a path with a newline" ) $forging = $r;
  $ran = trim((string)@file_get_contents($log));
  check("$name: destroy command", $ran === $destroyed, "ran '" . $ran . "'");
  check("$name: result", $r['ok'] === ($destroyed !== ""), json_encode($r));
  if ( $refusal !== "" ) check("$name: reason", strpos($r['blocked'] ?? "", $refusal) !== false, json_encode($r));
  if ( $refusal !== "" && strpos($refusal, "could not be checked") === false ) check("$name: the child is listed", in_array($refusal, $r['outside'] ?? array(), true), json_encode($r));
}

// A refusal as the page shows it: a line each for the path, the problem, each detail and what to do; a newline in a detail adds no line
$text = appdataCleanupNgExplain("/mnt/user/appdata/x", "Not destroyed", "Try again", array("a\nforged: line", "c"));
check("refusal layout", $text === "/mnt/user/appdata/x\nNot destroyed.\n- a forged: line\n- c\nWhat to do: Try again.", json_encode($text));
check("refusal without a path", appdataCleanupNgExplain("", "Docker isn't running", "Start Docker") === "Docker isn't running.\nWhat to do: Start Docker.");

// The refusal goes to syslog, which makes each line of a message its own record: listen on /dev/log
$listener = @stream_socket_server("udg:///dev/log", $errno, $errstr, STREAM_SERVER_BIND);
appdataCleanupNgLog("zfs destroy failed for cache/appdata/app: " . $forging['message'], LOG_WARNING);
$records = array();
while ( $listener ) {
  $ready = array($listener); $none = null; $none2 = null;
  if ( ! stream_select($ready, $none, $none2, 1) ) break;
  $records[] = stream_socket_recvfrom($listener, 8192);
}
@unlink("/dev/log");
check("log: a newline in a mount path stays in one record", strpos($forging['message'], "\n") !== false && count($records) === 1 && strpos($records[0], "x forged: line") !== false, json_encode($records));

// rm -rf crosses into anything mounted inside the folder, in any of its views
$table = "$bin/mountinfo";
file_put_contents($table, implode("\n", array(
  "36 25 0:30 / /mnt/cache rw - zfs cache rw",
  "37 36 0:31 / /mnt/cache/appdata/app rw - zfs cache/appdata/app rw",
  "38 37 0:32 / /mnt/cache/appdata/app/db rw - zfs cache/appdata/app/db rw",
  "39 25 0:33 / /mnt/disk1/appdata/arr/media rw - xfs /dev/md1 rw",
  "40 36 0:34 / /mnt/cache/appdata/application/x rw - zfs cache/appdata/application/x rw",
  "41 36 0:35 / /mnt/cache/appdata/my\\040app/cache rw - zfs cache/appdata/my_app/cache rw",
  "42 36 0:36 / /mnt/cache/appdata/app\\040/db rw - zfs cache/other rw",
  "43 36 0:30 /appdata/media /mnt/cache/appdata/bound rw - zfs cache rw",
  "44 25 0:37 / /mnt/user0/appdata/nas/share rw - cifs //nas/share rw",
)) . "\n");
$mounts = array(
  "a nested dataset"            => array("/mnt/cache/appdata/app", array("/mnt/cache/appdata/app", "/mnt/cache/appdata/app/db")),
  "the array-disk view"         => array("/mnt/user/appdata/arr", array("/mnt/disk1/appdata/arr/media")),
  "a sibling with that prefix"  => array("/mnt/cache/appdata/app/db", array("/mnt/cache/appdata/app/db")),
  "a bind at the folder itself" => array("/mnt/cache/appdata/bound", array("/mnt/cache/appdata/bound")),
  "an escaped space"            => array("/mnt/cache/appdata/my app", array("/mnt/cache/appdata/my app/cache")),
  "the pool above it"           => array("/mnt/cache/appdata/other", array()),
  "a name ending in a space"    => array("/mnt/cache/appdata/app ", array("/mnt/cache/appdata/app /db")),
  "through /mnt/user, the pool" => array("/mnt/user/appdata/app", array("/mnt/cache/appdata/app", "/mnt/cache/appdata/app/db")),
  "through /mnt/user0, the disk" => array("/mnt/user0/appdata/arr", array("/mnt/disk1/appdata/arr/media")),
  "a mount made through /mnt/user0" => array("/mnt/user0/appdata/nas", array("/mnt/user0/appdata/nas/share")),
  "a pool path, not the disk"   => array("/mnt/cache/appdata/arr", array()),
);
foreach ( $mounts as $name => $case ) {
  $got = appdataCleanupNgMountsInside($case[0], $table);
  check("mounts inside, $name", $got === $case[1], json_encode($got));
}
check("mounts inside, prefix is not a parent", appdataCleanupNgMountsInside("/mnt/cache/appdata/app", $table) === array("/mnt/cache/appdata/app", "/mnt/cache/appdata/app/db"), "application/x must not count");
check("mounts inside, unreadable table", appdataCleanupNgMountsInside("/mnt/cache/appdata/app", "$bin/missing") === null);
file_put_contents("$bin/empty", "");
check("mounts inside, empty table", appdataCleanupNgMountsInside("/mnt/cache/appdata/app", "$bin/empty") === null);
file_put_contents("$bin/short", "36 25 0:30 /\n");
check("mounts inside, malformed row", appdataCleanupNgMountsInside("/mnt/cache/appdata/app", "$bin/short") === null);

// The dataset a folder resolves to: its own mountpoint exactly, or through /mnt/user the only one at that folder
putenv("FAKE_LIST=" . implode('\\n', array(
  "cache/appdata/app\\tyes\\t/mnt/cache/appdata/app", "fast/appdata/app\\tyes\\t/mnt/fast/appdata/app",
  "cache/appdata/solo\\tyes\\t/mnt/cache/appdata/solo", "fast/appdata/old\\tno\\t/mnt/fast/appdata/old",
  "cache/appdata/split\\tyes\\t/mnt/cache/appdata/split", "cache/appdata/moved\\tyes\\t/mnt/cache/appdata/moved")) . '\\n');
$live = "$bin/resolve-mountinfo";
file_put_contents($live, implode("\n", array(
  "36 25 0:30 / /mnt/cache/appdata/app rw - zfs cache/appdata/app rw",
  "37 25 0:31 / /mnt/fast/appdata/app rw - zfs fast/appdata/app rw",
  "38 25 0:32 / /mnt/cache/appdata/solo rw - zfs cache/appdata/solo rw",
  "39 25 0:33 / /mnt/cache/appdata/split rw - zfs cache/appdata/split rw",
  "40 25 0:34 / /mnt/cache/appdata/before rw - zfs cache/appdata/moved rw",   // renamed with -u: still mounted at the old path
)) . "\n");
foreach ( array("cache/appdata/solo", "fast/appdata/old", "cache/appdata/split", "disk1/appdata/split") as $dir ) @mkdir("/mnt/$dir", 0755, true);
putenv("FAKE_LIST_FAIL=0");
$resolves = array(
  "/mnt/cache/appdata/app"  => "cache/appdata/app",
  "/mnt/fast/appdata/app"   => "fast/appdata/app",
  "/mnt/cache/appdata/app " => "",
  "/mnt/user/appdata/app"   => "",
  "/mnt/user/appdata/solo"  => "cache/appdata/solo",
  "/mnt/disk1/appdata/solo" => "",
  "/mnt/user/appdata/old"   => "",   // an unmounted replica holds none of the folder
  "/mnt/fast/appdata/old"   => "",
  "/mnt/user/appdata/split" => "",   // destroying the dataset would leave the disk1 copy
  "/mnt/cache/appdata/moved" => "",  // its mountpoint property, where it isn't mounted
  "/mnt/cache/appdata/before" => "", // where it is mounted, which the rm branch refuses as a mount point
);
foreach ( $resolves as $path => $dataset ) {
  $got = appdataCleanupNgResolveZfsDataset($path, $live);
  check("dataset for '$path'", $got === $dataset, json_encode($got));
}

check("dataset with an unreadable mount table: none", appdataCleanupNgResolveZfsDataset("/mnt/cache/appdata/app", "$bin/missing") === "");

// a file preview stays inside appdata, whatever the path or link says, and reads only the start
$app = "/mnt/user/appdata/peek"; $out = "/mnt/user/other";
@mkdir($app, 0777, true); @mkdir($out, 0777, true); @mkdir("/mnt/user/appdata-old", 0777, true);
file_put_contents("$app/a.yml", "port: 80\n"); file_put_contents("$app/b.db", "SQLite\0x"); file_put_contents("$app/big.log", str_repeat("x", 70000));
file_put_contents("$app/empty", ""); file_put_contents("$out/secret", "s"); file_put_contents("/mnt/user/appdata-old/secret", "s");
symlink("$out/secret", "$app/link"); symlink($out, "$app/dirlink"); symlink("$app/a.yml", "$app/inner"); exec("mkfifo $app/pipe");
$peeks = array(   // path => the text shown, false for a file with none, null when refused
  "$app/a.yml" => "port: 80\n", "$app/inner" => "port: 80\n", "$app/big.log" => str_repeat("x", 65536), "$app/b.db" => false, "$app/empty" => false,
  "$app/link" => null, "$app/dirlink/secret" => null, "$app/../../other/secret" => null, "$out/secret" => null, "/mnt/user/appdata-old/secret" => null,
  "$app/pipe" => null, $app => null, "$app/missing" => null, "$app/a.yml\0" => null, "" => null, "/etc/passwd" => null,
);
foreach ( $peeks as $path => $text ) {
  $got = appdataCleanupNgPeek($path);
  check("peek at '" . addcslashes($path, "\0") . "'", $text === null ? $got === null : is_array($got) && $got['text'] === ($text === false ? null : $text), substr(json_encode($got), 0, 200));
}
check("peek says how much is shown", strpos(appdataCleanupNgPeek("$app/big.log")['info'], "First 64.0 KiB of 68.4 KiB") === 0);
exec("rm -r $app $out /mnt/user/appdata-old");

@unlink($log); @unlink($table); @unlink($live); @unlink("$bin/empty"); @unlink("$bin/short"); @unlink("$bin/zfs"); @rmdir($bin);
if ( $fail ) exit(1);
echo "delete scope tests passed (" . (count($cases) + count($mounts) + count($resolves) + count($peeks) + 7) . " cases)\n";
