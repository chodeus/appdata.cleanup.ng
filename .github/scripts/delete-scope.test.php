<?php
// What a delete can reach: nested mounts, and the dataset a folder is, with a fake zfs first on PATH. And what a preview can.
// It writes /dev/log and folders under /mnt, so it runs only in a throwaway container: docker run ... php:8.2-cli
require __DIR__ . "/throwaway-container.php";
acngTestRefuseUnlessThrowaway(array("/dev/log", "/mnt"));
$helpers = $argv[1] ?? __DIR__ . "/../../source/appdata.cleanup.ng/usr/local/emhttp/plugins/appdata.cleanup.ng/include/helpers.php";
require $helpers;

$bin = sys_get_temp_dir() . "/acng-zfs-" . getmypid();
@mkdir($bin);
file_put_contents("$bin/zfs", "#!/bin/sh\nprintf '%b' \"\$FAKE_LIST\"\nexit \${FAKE_RC:-0}\n");
chmod("$bin/zfs", 0755);
putenv("PATH=$bin:" . getenv("PATH"));

$fail = 0;
function check($name, $ok, $detail = "") {
  global $fail;
  if ( ! $ok ) { $fail++; echo "FAIL: $name $detail\n"; }
}
// A refusal as the page shows it: a line each for the path, the problem, each detail and what to do; a newline in a detail adds no line
$text = appdataCleanupNgExplain("/mnt/user/appdata/x", "Not destroyed", "Try again", array("a\nforged: line", "c"));
check("refusal layout", $text === "/mnt/user/appdata/x\nNot destroyed.\n- a forged: line\n- c\nWhat to do: Try again.", json_encode($text));
check("refusal without a path", appdataCleanupNgExplain("", "Docker isn't running", "Start Docker") === "Docker isn't running.\nWhat to do: Start Docker.");

// The refusal goes to syslog, which makes each line of a message its own record: listen on /dev/log
$listener = @stream_socket_server("udg:///dev/log", $errno, $errstr, STREAM_SERVER_BIND);
appdataCleanupNgLog("mounted at /mnt/disk1/x\nforged: line", LOG_WARNING);
$records = array();
while ( $listener ) {
  $ready = array($listener); $none = null; $none2 = null;
  if ( ! stream_select($ready, $none, $none2, 1) ) break;
  $records[] = stream_socket_recvfrom($listener, 8192);
}
@unlink("/dev/log");
check("log: a newline in a mount path stays in one record", count($records) === 1 && strpos($records[0], "x forged: line") !== false, json_encode($records));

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
putenv("FAKE_RC=1");
check("dataset while zfs can't list them: none, and the next look asks again", appdataCleanupNgResolveZfsDataset("/mnt/cache/appdata/app", $live) === "");
putenv("FAKE_RC=0");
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

@unlink($table); @unlink($live); @unlink("$bin/empty"); @unlink("$bin/short"); @unlink("$bin/zfs"); @rmdir($bin);
if ( $fail ) exit(1);
echo "delete scope tests passed (" . (count($mounts) + count($resolves) + count($peeks) + 8) . " cases)\n";
