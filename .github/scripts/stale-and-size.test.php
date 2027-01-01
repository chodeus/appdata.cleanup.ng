<?php
// Stale templates, folder sizes, the scan's list, what a delete refuses and logs, the folder tree, a file's preview and ZFS datasets. It writes the paths below, so run it only in a throwaway container:
// docker run ... -e ACNG_TEST_CA_HELPERS=<CA's include/helpers.php> php:8.2-cli php .github/scripts/stale-and-size.test.php
require __DIR__ . "/throwaway-container.php";
acngTestRefuseUnlessThrowaway(array("/boot/config", "/dev/log", "/etc/libvirt", "/mnt", "/var/lib/appdata.cleanup.ng", "/var/lib/docker", "/var/log/plugins", "/var/log/syslog", "/usr/local/emhttp", "/tmp/acng-bin", "/tmp/acng-pool", "/tmp/acng-slow", "/tmp/victim.json"));
$ca = (string)getenv("ACNG_TEST_CA_HELPERS");
if ( ! is_file($ca) ) { fwrite(STDERR, "ACNG_TEST_CA_HELPERS must name Community Applications' include/helpers.php\n"); exit(2); }
require $ca;
$helpers = realpath($argv[1] ?? __DIR__ . "/../../source/appdata.cleanup.ng/usr/local/emhttp/plugins/appdata.cleanup.ng/include/helpers.php");
require $helpers;

$fail = 0;
function check($name, $ok, $detail = "") {
  global $fail;
  if ( ! $ok ) { $fail++; echo "FAIL: $name $detail\n"; }
}
function put($path, $body) { @mkdir(dirname($path), 0755, true); file_put_contents($path, $body); }
function wipe($dir) { if ( is_dir($dir) || is_link($dir) ) proc_close(proc_open(array("rm", "-rf", $dir), array(), $pipes)); }   // no shell: escapeshellarg() drops bytes that aren't UTF-8
function paths(...$configs) { return implode("", $configs); }
function cfg($type, $target, $value) { return "  <Config Name=\"x\" Target=\"$target\" Default=\"\" Mode=\"rw\" Description=\"\" Type=\"$type\" Display=\"always\" Required=\"false\" Mask=\"false\">$value</Config>\n"; }
function template($name, $configs) { return "<?xml version=\"1.0\"?>\n<Container version=\"2\">\n" . ( $name === null ? "" : "  <Name>$name</Name>\n" ) . "  <Repository>x/y</Repository>\n$configs</Container>\n"; }
function logged($do) {   // the lines $do sends to the system log
  $syslog = stream_socket_server("udg:///dev/log", $errno, $error, STREAM_SERVER_BIND);
  $do();
  stream_set_blocking($syslog, false);
  $lines = "";
  while ( ($line = (string)stream_socket_recvfrom($syslog, 65535)) !== "" ) $lines .= "$line\n";
  fclose($syslog); unlink("/dev/log");
  return $lines;
}

$tpl = "/boot/config/plugins/dockerMan/templates-user";
$A = "/mnt/user/appdata";
acngTestFakeCommands();

// Stale templates: one per template whose container isn't installed, with the appdata folder it would use
wipe($tpl);
put("$tpl/my-Plex.xml", template("Plex", cfg("Path", "/config", "$A/plex")));
put("$tpl/my-solo.xml", template("solo", cfg("Path", "/config", "$A/solo")));
put("$tpl/my-multi.xml", template("multi", paths(cfg("Variable", "TZ", "UTC"), cfg("Path", "/data", "/mnt/user/media"), cfg("Path", "/cache", "$A/multi-cache"), cfg("Path", "/config", "$A/multi"))));
put("$tpl/my-fallback.xml", template("fallback", paths(cfg("Path", "/data", "$A/first/data"), cfg("Path", "/other", "$A/second"))));
put("$tpl/my-nopath.xml", template("nopath", paths(cfg("Path", "", "$A/notarget"), cfg("Variable", "APPDIR", "$A/varonly"))));   // Unraid maps no path without a container side
put("$tpl/my-noconfig.xml", template("noconfig", ""));
put("$tpl/my-noname.xml", template(null, cfg("Path", "/config", "$A/noname")));
put("$tpl/my-broken.xml", "<Container><Name>broken</Name>");
$stale = array();
foreach ( appdataCleanupNgStaleTemplates(array(" plex ")) as $t ) $stale[$t['name']] = array($t['appdata'], basename($t['file']));
$expected = array(
  "fallback" => array("$A/first/data", "my-fallback.xml"),
  "multi" => array("$A/multi", "my-multi.xml"),
  "noconfig" => array("", "my-noconfig.xml"),
  "nopath" => array("", "my-nopath.xml"),
  "solo" => array("$A/solo", "my-solo.xml"),
);
ksort($stale);
check("stale templates: installed, nameless and broken ones left out; a /config path wins, else the first appdata path the app would get", $stale === $expected, json_encode($stale));
check("stale templates: a row for each", substr_count($list = appdataCleanupNgStaleList(array("plex")), "class='staletpl'") === count($expected), $list);
$none = appdataCleanupNgStaleList(array_merge(array("plex"), array_keys($expected)));
check("stale templates: with every other one installed, the page doesn't claim it for the nameless and broken ones", strip_tags($none) === "No templates of removed apps found.", $none);
check("stale templates: a single <Config> arrives as a record", isset(readXmlFile("$tpl/my-solo.xml")['Config']['@attributes']));

// Folder sizes: du's figure, kept for an hour by mtime in a private file that a planted link can't redirect
$cacheDir = "/var/lib/appdata.cleanup.ng";
$cache = "$cacheDir/sizecache.json";
wipe($cacheDir); wipe("$A/sized");
put("$A/sized/blob", str_repeat("x", 5000));
$du = (int)strtok(trim((string)shell_exec("du -sb " . escapeshellarg("$A/sized"))), "\t ");
check("size: a missing folder is -1", appdataCleanupNgFolderSizeBytes("$A/gone") === -1);
check("size: a file is -1", appdataCleanupNgFolderSizeBytes("$A/sized/blob") === -1);
$bytes = appdataCleanupNgFolderSizeBytes("$A/sized");
check("size: du's figure", $bytes === $du && $bytes >= 5000, "$bytes vs $du");
$mtime = filemtime("$A/sized");
check("size: cached in a private file", is_file($cache) && (fileperms($cache) & 0777) === 0600 && array_slice(json_decode(file_get_contents($cache), true)["$A/sized"], 0, 2) === array($mtime, $du), @file_get_contents($cache));
foreach ( array("measured 50 minutes ago is used" => array($mtime, 123, time() - 3000), "over an hour old is not" => array($mtime, 456, time() - 3700), "from before the clock went back is not" => array($mtime, 654, time() + 7200), "without its time is not" => array($mtime, 789)) as $what => $entry ) {
  file_put_contents($cache, json_encode(array("$A/sized" => $entry)));
  $bytes = appdataCleanupNgFolderSizeBytes("$A/sized");
  check("size: a kept figure $what", $bytes === ( $entry[1] === 123 ? 123 : $du ), $bytes);
}
file_put_contents($cache, json_encode(array("$A/sized" => array($mtime, 123, time()))));
touch("$A/sized", $mtime + 60);
check("size: a changed mtime measures again", appdataCleanupNgFolderSizeBytes("$A/sized") === $du);
check("size: and caches the new figure", array_slice(json_decode(file_get_contents($cache), true)["$A/sized"], 0, 2) === array($mtime + 60, $du), file_get_contents($cache));
symlink("$A/sized", "$A/sizedlink");
appdataCleanupNgFolderSizeBytes("$A/sizedlink");
check("size: keyed by the real path", array_keys(json_decode(file_get_contents($cache), true)) === array("$A/sized"), file_get_contents($cache));
unlink($cache);
file_put_contents("/tmp/victim.json", json_encode(array("$A/sized" => array($mtime + 60, 999, time()))));
symlink("/tmp/victim.json", $cache);
check("size: a planted link is not read", appdataCleanupNgFolderSizeBytes("$A/sized") === $du);
check("size: nor written through", json_decode(file_get_contents("/tmp/victim.json"), true)["$A/sized"][1] === 999 && ! is_link($cache) && is_file($cache));
check("size: no temp file left", glob("$cacheDir/*.tmp") === array());
wipe($cacheDir);
mkdir($cacheDir, 0700);
mkdir($cache);
check("size: a cache that can't be replaced leaves no temp file", appdataCleanupNgFolderSizeBytes("$A/sized") === $du && glob("$cacheDir/*.tmp") === array(), json_encode(glob("$cacheDir/*")));
wipe($cacheDir);
mkdir($cacheDir, 0755);
check("size: still measured when the cache folder isn't private", appdataCleanupNgFolderSizeBytes("$A/sized") === $du);
check("size: but nothing cached there", ! file_exists($cache));


// Two scans at once, each measuring a different folder with a slowed du, in both orders: the cache keeps both
@mkdir("/tmp/acng-slow", 0755);
file_put_contents("/tmp/acng-slow/du", "#!/bin/sh\nsleep 1\nexec " . trim((string)shell_exec("command -v du")) . " \"\$@\"\n");
chmod("/tmp/acng-slow/du", 0755);
put("$A/racea/f", "a"); put("$A/raceb/f", "bb");
foreach ( array(array("racea", "raceb"), array("raceb", "racea")) as $order ) {
  wipe($cacheDir);
  $procs = array();
  foreach ( $order as $i => $folder ) {
    $code = "require " . var_export($helpers, true) . "; usleep(" . ($i * 200000) . "); appdataCleanupNgFolderSizeBytes(" . var_export("$A/$folder", true) . ");";
    $procs[] = proc_open(array("env", "PATH=/tmp/acng-slow:" . getenv("PATH"), PHP_BINARY, "-r", $code), array(), $pipes);
  }
  foreach ( $procs as $proc ) proc_close($proc);
  $keys = array_keys((array)json_decode((string)@file_get_contents($cache), true));
  sort($keys);
  check("size: two scans at once (" . implode(" then ", $order) . ") both stay cached", $keys === array("$A/racea", "$A/raceb"), json_encode($keys));
}

// The scan's list, through the real exec.php: only Docker's API is faked, by the line it sends, behind Unraid's own way to ask for it
$plugins = "/usr/local/emhttp/plugins";
put("$plugins/dynamix.docker.manager/include/DockerClient.php", '<?php class DockerClient {
  function getDockerJSON($url, $method = "GET", &$code = null, $callback = null) {
    $line = json_decode(getenv("ACNG_DOCKER"), true)[$url];
    if ( $line === null ) { echo "Couldn\'t create socket: [2] No such file or directory"; return array(); }
    $code = strpos($line, "{\"message\"") === 0 ? "Server error" : true;
    if ( $callback ) $callback($line);
    return (array)json_decode($line, true);
  }
}');
@mkdir("$plugins/community.applications/include", 0755, true);
copy($ca, "$plugins/community.applications/include/helpers.php");
symlink(dirname($helpers, 2), "$plugins/appdata.cleanup.ng");
@mkdir("/var/lib/docker/tmp", 0755, true);   // Docker running
// Unraid's Docker settings: where appdata is, and where Docker keeps its own storage, which they always name
function dockerCfg($appdata, $storage = "/mnt/user/system/docker/docker.img") { put("/boot/config/docker.cfg", "DOCKER_ENABLED=\"yes\"\nDOCKER_IMAGE_FILE=\"$storage\"\nDOCKER_APP_CONFIG_PATH=\"$appdata/\"\n"); }
dockerCfg($A);
require "$plugins/dynamix.docker.manager/include/DockerClient.php";
require dirname($helpers) . "/inuse.php";
require dirname($helpers) . "/scripts.php";
putenv("ACNG_DOCKER=" . json_encode(array("/x" => '{"message":"page not found"}')));
check("docker: an error reply is no answer", appdataCleanupNgDockerGet("/x") === null);
$docker = array();   // a line for Docker to send instead of the usual one, by URL; null when it can't be reached
// what the page gets back for a post, with these containers installed (name => its one mapping)
function post($fields, $binds, $script = "exec.php") {
  global $docker;
  $containers = array();
  foreach ( $binds as $name => $bind ) {
    list($source, $target) = explode(":", $bind);
    $containers[] = array("Names" => array("/$name"), "Mounts" => array(array("Type" => "bind", "Source" => $source, "Destination" => $target, "Mode" => "", "RW" => true, "Propagation" => "rprivate")));
  }
  $answers = $docker + array("/containers/json?all=1" => json_encode($containers), "/volumes" => '{"Volumes":[],"Warnings":null}');
  $env = array("PATH" => getenv("PATH"), "ACNG_DOCKER" => json_encode($answers), "ACNG_POST" => json_encode($fields), "ACNG_SCRIPT" => $script);
  $code = '$_POST = json_decode(getenv("ACNG_POST"), true); require "/usr/local/emhttp/plugins/appdata.cleanup.ng/include/" . getenv("ACNG_SCRIPT");';
  $child = proc_open(array(PHP_BINARY, "-r", $code), array(1 => array("pipe", "w")), $pipes, null, $env);
  $reply = stream_get_contents($pipes[1]);
  proc_close($child);
  return $reply;
}
// the list as the page shows it: each warning line and each folder
function scan($binds, $fsscan = "no") {
  $dom = new DOMDocument();
  @$dom->loadHTML('<?xml encoding="utf-8"?>' . post(array("action" => "getOrphanAppdata", "fsscan" => $fsscan), $binds));
  $page = new DOMXPath($dom);
  $list = array();
  foreach ( $page->query("//div[@class='acng-section' or @class='acng-row']") as $item ) {
    $path = $page->query(".//*[@class='acng-path']", $item)->item(0);
    $list[] = $path ? $path->textContent : trim($item->textContent);
  }
  return $list;
}
$reach = function($names, $uses = "it uses", $set = null) { return "\u{26A0} $names can open all of appdata, so the plugin can't tell if $uses a folder below. Keep any folder you set " . ( $set ?? $names ) . " to use."; };
$noApps = "\u{26A0} Docker has no apps right now, so every app's folder looks left over. Setting Docker up again? Install your apps first.";
wipe($tpl); wipe($A);
put("$tpl/my-deep.xml", template("deep", cfg("Path", "/config", "$A/media/deep")));
put("$tpl/my-old.xml", template("old", cfg("Path", "/config", "$A/old")));
foreach ( array("media/deep", "old", "nosaved") as $folder ) @mkdir("$A/$folder", 0755, true);
$media = array("backup" => "$A/media:/media:ro");
$rows = array("$A/old");
$list = scan($media);
check("scan: a folder inside the one an installed container maps is not offered", $list === $rows, json_encode($list));
$list = scan($media + array("FileZilla" => "/mnt/user:/data"));
check("scan: a whole-share mount is named once above the rows", $list === array_merge(array($reach("FileZilla")), $rows), json_encode($list));
$list = scan($media + array("FileZilla" => "/mnt/user:/data"), "yes");
$unsaved = array("\u{26A0} The plugin can't tell what this is. Look inside before you delete it.", "$A/nosaved");
check("scan: still once with the filesystem scan on", $list === array_merge(array($reach("FileZilla")), $rows, $unsaved), json_encode($list));
$reply = post(array("action" => "getOrphanAppdata"), $media + array("old" => "$A/old:/config"));
check("scan: with nothing left over, the page says how many more the extra scan has", strpos($reply, "<div class='acng-empty'>No leftover folders found. The first box above lists 1 more that the plugin can't match to an app.</div>") === 0, $reply);
rmdir("$A/nosaved");
$reply = post(array("action" => "getOrphanAppdata"), $media + array("old" => "$A/old:/config"));
check("scan: and only that when it has none", $reply === "<div class='acng-empty'>No leftover folders found.</div>", $reply);
mkdir("$A/nosaved");
// Select All leaves out what needs a look first: what the plugin can't match, and everything while Docker has no apps
foreach ( array("an app is installed" => $media, "Docker has no apps" => array()) as $when => $binds ) {
  $reply = post(array("action" => "getOrphanAppdata", "fsscan" => "yes", "stale" => "yes"), $binds);
  preg_match_all("/class='appdata( acng-look)?' value='([^']*)' data-warning='([^']*)'/", $reply, $m);
  check("select all: $when: which rows it leaves out", array_combine($m[2], $m[1]) === ( $binds ? array("$A/old" => "", "$A/nosaved" => " acng-look") : array("$A/media/deep" => " acng-look", "$A/old" => " acng-look", "$A/nosaved" => " acng-look") ), $reply);
  check("select all: $when: templates", ( strpos($reply, "selectAllTpl") !== false ) === (bool)$binds && strpos($reply, "my-old.xml' data-folder='1'>") !== false && strpos($reply, "my-old.xml &middot; its folder is still there: $A/old<") !== false, $reply);
  check("select all: $when: the delete's question says which can't be matched", end($m[3]) === "The plugin can&#039;t tell what this is." && $m[3][0] === "", $reply);
}
// A template's row names its folder, which the delete's question then says to delete first, only while the list above offers that folder
$asked = array("action" => "getOrphanAppdata", "stale" => "yes");
$bare = "my-old.xml'><span class='acng-tname'>old</span><span class='acng-ipath'>my-old.xml</span>";
$reply = post($asked, $media + array("old again" => "$A/old:/config"));
check("templates: a folder that an app installed under another name uses isn't named", strpos($reply, $bare) !== false, $reply);
put("/boot/config/plugins/appdata.cleanup.ng/ignore.list", "$A/old\n");
$reply = post($asked, $media);
check("templates: nor one on the ignore list", strpos($reply, $bare) !== false, $reply);
unlink("/boot/config/plugins/appdata.cleanup.ng/ignore.list");
$docker = array("/volumes" => '{"message":"page not found"}');
$reply = post($asked, $media);
check("templates: nor any while the plugin can't tell what is in use", strpos($reply, $bare) !== false, $reply);
$docker = array();
put("$tpl/my-old.xml", template("old", cfg("Path", "/config", "/mnt/cache/appdata/old/")));
$reply = post($asked, $media);
check("templates: a folder is named as its row above shows it", preg_match("#class='acng-path'>([^<]*old[^<]*)<#", $reply, $m) && strpos($reply, "its folder is still there: $m[1]<") !== false, $reply);
put("$tpl/my-old.xml", template("old", cfg("Path", "/config", "$A/old")));
// /mnt/user0 is the same share without its pools: a container that maps a folder through it uses that folder
$array = $media + array("app" => "/mnt/user0/appdata/old:/config");
put("/mnt/user0/appdata/old/live.db", "x");
put("$A/old/live.db", "x");
$list = scan($array, "yes");
check("scan: a folder a container maps through /mnt/user0 is not offered", $list === $unsaved, json_encode($list));
symlink("$A/old", "$A/media/link");   // on a pool only: the mover can take a link off the array while its container runs
$list = scan($media + array("app" => "/mnt/user0/appdata/media/link:/config"), "yes");
unlink("$A/media/link");
check("scan: nor one a container reaches through a link the array no longer holds", $list === $unsaved, json_encode($list));
$delete = array("action" => "deleteAppdata", "folders" => array("$A/old"));
$reply = post($delete, $array);
check("delete: a folder a container maps through /mnt/user0 is refused", is_file("$A/old/live.db") && strpos($reply, "\napp is installed and uses this folder, so it was kept.\nWhat to do: To delete it, remove app, or its mapping, first.") !== false, $reply);
$line = logged(function() use (&$reply, $delete, $media) { $reply = post($delete, $media); });
clearstatcache();
check("delete: a folder goes once no container maps it, and the log names it", ! file_exists("$A/old") && $reply === "deleted" && strpos($line, "deleted folder $A/old\n") !== false, $reply . $line);
@mkdir("$A/old", 0755);
wipe("/mnt/user0");
$tank = $media + array("Plex" => "/mnt/tank:/media");
@mkdir("/mnt/tank/films", 0755, true);
$list = scan($tank);
check("scan: a mount of a pool that holds no appdata is not named", $list === $rows, json_encode($list));
@mkdir("/mnt/tank/appdata", 0755);
$list = scan($tank);
check("scan: it is once that pool holds some", $list === array_merge(array($reach("Plex")), $rows), json_encode($list));
put("/var/log/plugins/compose.manager.plg", "");   // Compose Manager installed
$compose = function($bind) { put("/boot/config/plugins/compose.manager/projects/web <b>/docker-compose.yml", "services:\n  app:\n    image: x\n    volumes:\n      - $bind\n"); };
$compose("/mnt/user:/data");
$list = scan($media);
check("scan: a stopped stack with a whole-share mount is named as a stack, its name as text", $list === array_merge(array($reach("web <b> (Compose stack)")), $rows), json_encode($list));
// Appdata on an unassigned disk: /mnt/user reaches none of it, unless an appdata share is still there too (its folders are offered as well)
foreach ( array("/mnt/disks/ssd/appdata" => array($reach("krusader")), "/mnt/disks/appdata" => array($reach("web <b> (Compose stack) and krusader", "they use", "them"), "$A/media/deep")) as $disk => $expected ) {
  dockerCfg($disk);
  put("$tpl/my-old.xml", template("old", cfg("Path", "/config", "$disk/old")));
  @mkdir("$disk/old", 0755, true);
  $list = scan(array("krusader" => "/mnt/disks:/disks"));
  check("scan: with appdata at $disk, what reaches an offered folder is named", $list === array_merge($expected, array("$disk/old")), json_encode($list));
}
// Appdata set on /mnt/user0 itself: a folder used through /mnt/user or a pool is still that folder
$old = "/mnt/user0/appdata/old";
dockerCfg("/mnt/user0/appdata");
put("$tpl/my-deep.xml", template("deep", cfg("Path", "/config", "/mnt/user0/appdata/media/deep")));
put("$tpl/my-left.xml", template("left", cfg("Path", "/config", "/mnt/user0/appdata/left")));
put("$tpl/my-old.xml", template("old", cfg("Path", "/config", $old)));
foreach ( array("media/deep", "left") as $folder ) @mkdir("/mnt/user0/appdata/$folder", 0755, true);
foreach ( array($A, "/mnt/cache/appdata") as $view ) {
  $stacks = "A Compose stack uses this folder, so it was kept.";   // also with its container there, which only removing the stack takes away
  foreach ( array("container" => "app is installed and uses this folder, so it was kept.", "stack" => $stacks, "stack with its container" => $stacks) as $by => $reason ) {
    put("$old/live.db", "x");
    $compose($by === "container" ? "/srv/web:/data" : "$view/old:/config");
    $binds = array("backup" => "$view/media:/media:ro") + ( $by === "stack" ? array() : array("app" => "$view/old:/config") );
    $list = scan($binds);
    check("scan: with appdata at /mnt/user0, a folder a $by uses through $view is not offered, nor one inside a container's folder there", $list === array("/mnt/user0/appdata/left"), json_encode($list));
    $reply = post(array("action" => "deleteAppdata", "folders" => array($old)), $binds);
    check("delete: with appdata at /mnt/user0, a folder a $by uses through $view is refused", is_file("$old/live.db") && strpos($reply, $reason) !== false, $reply);
  }
}

// What else uses folders in appdata: a Docker volume (also one no container has), a VM, Docker's and the VM service's own storage, a User Script, Mover Tuning
wipe($tpl); wipe($A); wipe("/mnt/user0");
unlink("/var/log/plugins/compose.manager.plg");
$vms = "/etc/libvirt/qemu";
$users = array(   // folder => what a delete of it says
  "media/deep" => "backup is installed and uses this folder", "vol dev" => "The Docker volume app_config uses this folder", "plugged" => "The Docker volume by_plugin uses this folder", "upper" => "The Docker volume layers uses this folder", "low, x=1" => "The Docker volume layers uses this folder",
  "Ann's VM, v2" => "The VM Home Assistant uses this folder", "shared" => "The VM Home Assistant uses this folder", "second" => "The VM Home Assistant uses this folder", "a, b" => "The VM Home Assistant uses this folder",
  "docker" => "Docker keeps its own storage in it", "libvirt" => "The VM service keeps its own storage in it", "domains" => "The VM service keeps its own storage in it", "isos" => "The VM service keeps its own storage in it", "drivers" => "The VM service keeps its own storage in it",
  "scripted" => "The User Script Nightly backup names this folder", "twice" => "The User Script Nightly backup names this folder", "my, scripts" => "The User Script copied names this folder", "mover" => "Mover Tuning's settings name this folder", "mover: list" => "Mover Tuning's settings name this folder",
);
$scripts = "/boot/config/plugins/user.scripts/scripts";
$mover = "/boot/config/plugins/ca.mover.tuning";
foreach ( array("user.scripts", "ca.mover.tuning") as $plugin ) put("/var/log/plugins/$plugin.plg", "");
put("$scripts/nightly/script", "#!/bin/bash\r\nBASE=\"$A\"   # everything\r\ntar czf /mnt/user/backup/all.tgz \$BASE\r\ncp -a \$BASE/. /mnt/user/backup\r\ntar czf /mnt/user/backup/one.tgz \"\$BASE/scripted\"\r\n");
put("$scripts/nightly/name", "Nightly backup\n");
put("$scripts/nightly2/script", "for app in twice; do du -s $A/\$app; done\n");
put("$scripts/nightly2/name", "Nightly backup");
put("$scripts/copied/script", "#!/bin/bash\npython3 '$A/my, scripts/run.py'\n");
put("$scripts/draft/description", "no script yet, it will use $A/left");
put("$mover/ca.mover.tuning.cfg", "beforeScript=\"/mnt/cache/appdata/mover/start.sh\"\nafterScript=\"\"");
put("$mover/shareOverrideConfig/media.cfg", "filelistf=\"yes\"\nfilelistv=\"$A/mover: list/keep.txt\"\n");
put("$mover/notes.txt", "$A/left\n");
$domainCfg = function($service, $domains = "/mnt/user/appdata/domains/") use ($A) { put("/boot/config/domain.cfg", "SERVICE=\"$service\"\nIMAGE_FILE=\"$A/libvirt/libvirt.img\"\nDOMAINDIR=\"$domains\"\nMEDIADIR=\"$A/isos/\"\nVIRTIOISO=\"$A/drivers/virtio-win.iso\"\n"); };
$domainCfg("enable");
dockerCfg($A, "$A/docker/docker.img");
put("$vms/Home Assistant.xml", "<domain type='kvm'>\n  <source file='$A/Ann&apos;s VM, v2/haos.qcow2'/>\n  <source dir='/mnt/user/'/>\n  <qemu:arg value='local,path=$A/shared,tag=x,path=$A/second,ro,path=$A/a,, b,ro'/>\n</domain>\n");
$docker["/volumes"] = json_encode(array("Warnings" => null, "Volumes" => array(
  array("Name" => "elsewhere", "Driver" => "local", "Mountpoint" => "/var/lib/docker/volumes/elsewhere/_data", "Options" => null),
  array("Name" => "app_config", "Driver" => "local", "Mountpoint" => "/var/lib/docker/volumes/app_config/_data", "Options" => array("device" => "$A/vol dev", "o" => "bind", "type" => "none")),
  array("Name" => "by_plugin", "Driver" => "local-persist", "Mountpoint" => "$A/plugged", "Options" => null),
  array("Name" => "layers", "Driver" => "local", "Mountpoint" => "/var/lib/docker/volumes/layers/_data", "Options" => array("device" => "overlay", "o" => "lowerdir=/srv/a:$A/low\\, x=1,upperdir=$A/upper,workdir=/srv/w", "type" => "overlay")),
)));
foreach ( array_merge(array_keys($users), array("left")) as $i => $folder ) {
  put("$A/$folder/live.db", "x");
  put("$tpl/my-$i.xml", template("app$i", cfg("Path", "/config", "$A/$folder")));
}
$list = scan($media);
check("scan: of the folders templates name, only the one nothing uses is offered, and a VM that shares all of /mnt/user is named", $list === array($reach("Home Assistant (VM)"), "$A/left"), json_encode($list));
wipe($tpl);
$line = logged(function() use (&$list, $media) { $list = scan($media, "yes"); });
check("scan: nor does the filesystem scan offer one of them", $list === array($reach("Home Assistant (VM)"), $unsaved[0], "$A/left"), json_encode($list));
check("scan: the log names what else than containers uses folders in appdata", strpos($line, "also_in_use_by=app_config (Docker volume) + by_plugin (Docker volume) + layers (Docker volume) + Home Assistant (VM) + Docker + VM service + copied (User Script) + Nightly backup (User Script) + Mover Tuning, offered=0, fs_offered=1") !== false, $line);
foreach ( $users as $folder => $reason ) {
  $reply = post(array("action" => "deleteAppdata", "folders" => array("$A/$folder")), $media);
  check("delete: $folder is refused, saying what uses it", is_file("$A/$folder/live.db") && strpos($reply, $reason) !== false, $reply);
}
// A pool that is left out of the user shares: /mnt/user doesn't show its folders
$apart = "/mnt/fast/appdata/apart";
put("$apart/live.db", "x");
put("$tpl/my-apart.xml", template("apart", cfg("Path", "/config", $apart)));
$list = scan($media);
check("scan: a folder that only a pool has is offered", in_array($apart, $list, true), json_encode($list));
put("$scripts/list/script", "for app in apart; do du -s /mnt/fast/appdata/\$app; done\n");
$list = scan($media);
check("scan: it isn't when a User Script has its name in a list", ! in_array($apart, $list, true), json_encode($list));
$reply = post(array("action" => "deleteAppdata", "folders" => array($apart)), $media);
check("delete: and then it is refused", is_file("$apart/live.db") && strpos($reply, "The User Script list names this folder") !== false, $reply);
unlink("$tpl/my-apart.xml"); wipe("$scripts/list"); wipe("/mnt/fast");
// Something that decides "in use" can't be read: nothing is offered and nothing is deleted. Stale templates need only the containers
$scanAll = array("action" => "getOrphanAppdata", "fsscan" => "yes", "stale" => "yes");
$refuses = function($what, $page, $answer, $templates = true) use ($A, $scanAll) {
  $reply = post($scanAll, array());
  check("$what: the page offers no folder and says why", strpos($reply, $page) !== false && strpos($reply, "class='appdata") === false && strpos($reply, "socket") === false, $reply);
  check("$what: stale templates are " . ( $templates ? "" : "not " ) . "listed", ( strpos($reply, "my-db.xml") !== false ) === $templates, $reply);
  $reply = post(array("action" => "deleteAppdata", "folders" => array("$A/left")), array());
  check("$what: a delete is refused", is_file("$A/left/live.db") && strpos($reply, $answer) === 0, $reply);
};
put("$tpl/my-db.xml", template("db", ""));
$answer = "Docker didn't answer, so the plugin can't tell which folders are in use.";
$bad = array("no socket" => null, "an error" => '{"message":"page not found"}', "an answer cut short" => '[{"Names":["/db"],"Mounts":[');
foreach ( $bad + array("a container without its mounts" => '[{"Names":["/db"],"State":"created"}]') as $why => $line ) {
  $docker = array("/containers/json?all=1" => $line);
  $refuses("container list: $why", "Docker isn't running (or its engine can't be reached)", $answer, false);
  $reply = post(array("action" => "deleteTemplates", "files" => array("$tpl/my-db.xml")), array());
  check("container list: $why: a template delete is refused", is_file("$tpl/my-db.xml") && strpos($reply, $answer) === 0, $reply);
}
$docker = array("/containers/json?all=1" => json_encode(array(array("Names" => array("/db"), "State" => "dead", "Mounts" => array(array("Source" => "$A/left"))))));
$reply = post($scanAll, array());
check("scan: a dead container, what a failed removal left, isn't installed", strpos($reply, "value='$A/left'") !== false && strpos($reply, "my-db.xml") !== false, $reply);
foreach ( $bad + array("no list in it" => '{"Warnings":null}') as $why => $line ) {
  $docker = array("/volumes" => $line);
  $refuses("volumes: $why", str_replace("'", "&#039;", $answer), $answer);
}
$docker = array("/volumes" => '{"Volumes":[],"Warnings":["list local-persist: connection refused"]}');   // Docker was started while that plugin was down
$answer = "Docker can't list every volume, so the plugin can't tell which folders are in use.\n- list local-persist: connection refused\nWhat to do: Start the volume plugin it names again, or remove it and restart Docker, then try again.";
$refuses("volumes: a volume plugin fails", nl2br(str_replace("'", "&#039;", $answer)), $answer);
$docker = array();
foreach ( array("docker.cfg" => "Unraid's Docker settings can't be read, so the plugin can't tell where Docker keeps its storage.", "domain.cfg" => "Unraid's VM settings can't be read, so the plugin can't tell which folders the VMs use.") as $cfg => $answer ) {
  $kept = file_get_contents("/boot/config/$cfg");
  foreach ( array("that doesn't parse" => $kept . "MORE=\"\n", "that is empty" => "") as $state => $body ) {
    put("/boot/config/$cfg", $body);
    $refuses("a $cfg $state", str_replace("'", "&#039;", $answer), $answer);
  }
  if ( $cfg === "docker.cfg" ) { unlink("/boot/config/$cfg"); $refuses("no $cfg", str_replace("'", "&#039;", $answer), $answer); }
  put("/boot/config/$cfg", $kept);
}
put("$tpl/my-a.xml", template("a", ""));
$line = logged(function() use (&$reply, $tpl) { $reply = post(array("action" => "deleteTemplates", "files" => array("$tpl/my-a.xml")), array()); });
check("template delete: when every one goes, the reply counts them and the log has nothing else", $reply === "deleted 1" && ! file_exists("$tpl/my-a.xml") && strpos($line, "deleted template my-a.xml\n") !== false && substr_count($line, "\n") === 1, $reply . $line);
foreach ( array("a", "b") as $name ) put("$tpl/my-$name.xml", template($name, ""));
$line = logged(function() use (&$reply, $tpl) { $reply = post(array("action" => "deleteTemplates", "files" => array("$tpl/my-a.xml", "$tpl/my-db.xml", "$tpl/my-b.xml")), array("db" => "/srv:/srv")); });
check("template delete: an installed app's stays, the others go", glob("$tpl/my-?.xml") === array() && is_file("$tpl/my-db.xml") && strpos($reply, "refused 1 of 3:\nmy-db.xml\nIt is gone, or its app is installed now") === 0, $reply);
check("template delete: the log names each one that went, and the one that didn't", substr_count($line, "deleted template ") === 2 && strpos($line, "deleted template my-a.xml\n") !== false && strpos($line, "deleted template my-b.xml\n") !== false && strpos($line, "refused/failed template delete: my-db.xml ") !== false, $line);
$scan = "Jan  1 00:00:00 Tower appdata.cleanup.ng[1]: scan - templates=150";
put("/var/log/syslog", "$scan\n" . str_repeat("Jan  1 00:00:01 Tower appdata.cleanup.ng[2]: deleted template my-app.xml\n", 150));
$reply = post(array("action" => "captureDiagnostics"), array());
check("diagnostics: after 150 templates went at once, the scan before them is still in it", strpos($reply, "  $scan\n") !== false && substr_count($reply, "deleted template my-app.xml") === 150, $reply);
unlink("/var/log/syslog");
$ignoreList = "/boot/config/plugins/appdata.cleanup.ng/ignore.list";
@mkdir(dirname($ignoreList), 0755, true);
symlink("/sys/kernel/uevent_seqnum", $ignoreList);   // it gives less than its size says, as a file does on a failing flash drive
$answer = "The ignore list can't be read, so the plugin can't tell which folders to leave alone.";
$refuses("the ignore list can't be read", str_replace("'", "&#039;", $answer), $answer);
$reply = post(array("action" => "ignorePath", "path" => "$A/left"), array());
check("ignore: a list that can't be read isn't replaced", $reply === "failed" && is_link($ignoreList), $reply);
unlink($ignoreList);
// So may a User Script, or Mover Tuning's settings for one share
$answer = "The User Scripts can't be read, so the plugin can't tell which folders they use.";
mkdir("$scripts/failing");
symlink("/sys/kernel/uevent_seqnum", "$scripts/failing/script");
$refuses("a User Script can't be read", str_replace("'", "&#039;", $answer), $answer);
unlink("$scripts/failing/script");
put("$scripts/failing/script", "ls $A\ncd " . str_repeat("x", 1100000));
$refuses("a User Script is too much for a search", str_replace("'", "&#039;", $answer), $answer);
wipe("$scripts/failing");
$unlisted = function($what, $folder) use ($refuses, &$answer) {   // root can list every folder
  chmod($folder, 0700);
  posix_seteuid(65534);
  $refuses("$what can't be listed", str_replace("'", "&#039;", $answer), $answer);
  posix_seteuid(0);
  chmod($folder, 0755);
};
$unlisted("the folder of the User Scripts", $scripts);
$unlisted("the folder of one User Script", "$scripts/copied");
$answer = "Mover Tuning's settings can't be read, so the plugin can't tell which folders it uses.";
$unlisted("the folder of Mover Tuning's settings for shares", "$mover/shareOverrideConfig");
symlink("/sys/kernel/uevent_seqnum", "$mover/shareOverrideConfig/tv.cfg");
$refuses("Mover Tuning's settings can't be read", str_replace("'", "&#039;", $answer), $answer);
unlink("$mover/shareOverrideConfig/tv.cfg");
foreach ( array($scripts, "$mover/shareOverrideConfig") as $folder ) rename($folder, "$folder.away");
$list = scan($media, "yes");
check("scan: User Scripts without a script and Mover Tuning without settings for a share block nothing", in_array("$A/left", $list, true) && in_array("$A/scripted", $list, true), json_encode($list));
foreach ( array($scripts, "$mover/shareOverrideConfig") as $folder ) rename("$folder.away", $folder);
foreach ( str_split("ebdac") as $name ) put("$scripts/z$name/script", "");
$found = array_keys(appdataCleanupNgUserScripts(array()));
check("scripts: by their folder's name, whatever order the disk has them in", array_slice($found, -5) === array("za", "zb", "zc", "zd", "ze"), json_encode($found));
foreach ( array("user.scripts", "ca.mover.tuning") as $plugin ) unlink("/var/log/plugins/$plugin.plg");   // uninstalled: their files stay, and from here on count for nothing
// A stack that can't be read whole may use any folder
put("/var/log/plugins/compose.manager.plg", "");
$compose("\${MISSING?}:/data");
$answer = "A Docker Compose stack can't be fully read, so the plugin can't tell which folders it uses.\n- web <b>";
$refuses("a stack can't be read", str_replace(array("'", "\n", "<b>"), array("&#039;", "<br />\n", "&lt;b&gt;"), $answer), $answer);
$cmCfg = "/boot/config/plugins/compose.manager/compose.manager.cfg";
put($cmCfg, "PROJECTS_FOLDER=\"/mnt/disks/gone\"\n");
$answer = "Compose Manager's stacks can't be found, so the plugin can't tell which folders they use.\n- Compose Manager: its stacks folder /mnt/disks/gone is missing or can't be read\nWhat to do: Check the stacks folder in Compose Manager's settings, and that its disk is mounted, then try again.";
$refuses("Compose Manager's stacks can't be found", nl2br(str_replace("'", "&#039;", $answer)), $answer);
unlink($cmCfg);
unlink("/var/log/plugins/compose.manager.plg");
// Docker's or the VMs' storage right in the appdata share: any folder there may be part of it, unless the VMs' own settings can be read
$shareItself = array("$A/", "/mnt/cache/appdata/", "/mnt/user0/appdata");
$answer = "Docker keeps its own storage right in the appdata share, so the plugin can't tell which folders are Docker's.";
foreach ( $shareItself as $share ) {
  dockerCfg($A, $share);
  $refuses("Docker's storage is $share", str_replace("'", "&#039;", $answer), $answer);
}
dockerCfg($A, "$A/docker/docker.img");
$domainCfg("enable", "$A/");
$list = scan($media, "yes");
check("scan: a VM service that runs may keep its VMs right in the appdata share", in_array("$A/left", $list, true), json_encode($list));
$answer = "The settings of the VMs can't be read, so the plugin can't tell which folders they use.";
foreach ( array("isn't there" => "/gone", "gives less than its size says, as after a read error," => "/sys/kernel/uevent_seqnum") as $state => $target ) {
  symlink($target, "$vms/Windows.xml");
  $refuses("a VM whose file $state can't be read", str_replace("'", "&#039;", $answer), $answer);
  unlink("$vms/Windows.xml");
}
wipe($vms);
$refuses("the VM service is on without its VMs", str_replace("'", "&#039;", $answer), $answer);
foreach ( $shareItself as $share ) {
  $domainCfg("disable", $share);
  $refuses("the VM service is off and keeps its VMs in $share", str_replace("'", "&#039;", $answer), $answer);
}
// What the page says about VMs: they are unknown only with the service off after it was set up, so after its image file was made
foreach ( array("on" => array("enable", true, false), "off" => array("disable", true, true), "off and never set up" => array("disable", false, false)) as $state => list($service, $image, $unknown) ) {
  $domainCfg($service);
  if ( ! $image ) unlink("$A/libvirt/libvirt.img");
  elseif ( ! is_file("$A/libvirt/libvirt.img") ) put("$A/libvirt/libvirt.img", "x");
  check("page: the VM service is $state: are there VMs it can't check?", appdataCleanupNgVmsUnknown() === $unknown);
}
$domainCfg("disable", "/mnt/user/");
$list = scan($media, "yes");
check("scan: a VM service that is off and keeps its VMs beside the appdata share blocks nothing", in_array("$A/left", $list, true), json_encode($list));
mkdir($vms, 0700);
posix_seteuid(65534);   // root can list every folder
$refuses("the VM service is off and its folder of VMs can't be listed", str_replace("'", "&#039;", $answer), $answer);
posix_seteuid(0);
rmdir($vms);
$domainCfg("disable");
$list = scan($media, "yes");
$several = "\u{26A0} The plugin can't tell what these are. Look inside before you delete one.";
check("scan: with the VM service off, its own folders are still in use, while its VMs can't be known", $list === array($several, "$A/Ann's VM, v2", "$A/a, b", "$A/left", "$A/low, x=1", "$A/mover", "$A/mover: list", "$A/my, scripts", "$A/plugged", "$A/scripted", "$A/second", "$A/shared", "$A/twice", "$A/upper", "$A/vol dev"), json_encode($list));
$docker = array("/containers/json?all=1" => '[{"Names":["/web/db","/db"],"Mounts":[]}]', "/volumes" => '{"Volumes":null,"Warnings":null}');   // --link gives db a second name
$reply = post($scanAll, array());
check("stale templates: an installed container is known by its own name", strpos($reply, "No templates of removed apps found.") !== false, $reply);
check("scan: with no volumes at all, folders are offered", strpos($reply, "value='$A/left'") !== false, $reply);
$reply = post(array("action" => "getOrphanAppdata"), array());
check("stale templates: listed only when asked for", strpos($reply, "acng-templates") === false, $reply);
$docker = array();
wipe($tpl); wipe($A); wipe("/etc/libvirt"); unlink("/boot/config/domain.cfg"); wipe(dirname($scripts)); wipe($mover);
// The ways a script names a folder: the script => the folders in use through it
$there = array("plex", "sonarr", "tautulli", "binhex-sab", "My App", "My App 2", "Ann's App", "sonarr-old", "node.red", "Kodi", "app1", "app2", "left", "appdata", "appdata-old", "media/bazarr", "media/jackett", "media/Ann's Films");
$shapes = array(
  "a plain path" => array("rsync -a $A/plex/ /mnt/user/backup/plex/", "plex"),
  "a pool's, a disk's and the array's view" => array("cp /mnt/cache/appdata/plex/a /mnt/disk3/appdata/sonarr/b\nls /mnt/user0/appdata/tautulli", "plex, sonarr, tautulli"),
  "a name with a space, in quotes" => array(". \"$A/My App/run.sh\"", "My App"),
  "a name with a space, escaped" => array("cp $A/My\\ App/a b", "My App"),
  "a name with a space, in quotes of its own" => array("cp $A/\"My App\"/a b", "My App"),
  "a name with another one in it" => array(". \"$A/My App 2/run.sh\"", "My App 2"),
  "a name with an apostrophe, in quotes" => array("cp \"$A/Ann's App/a\" b", "Ann's App"),
  "a name with an apostrophe, escaped" => array("cp $A/Ann\\'s\\ App/a b", "Ann's App"),
  "a command in quotes" => array("bash -c \"tar c $A/plex | gzip > '$A/sonarr/a.gz'\"", "plex, sonarr"),
  "what docker run maps" => array("docker run -v $A/plex:/config -v \"$A/My App:/app\" --mount type=bind,source=$A/sonarr,target=/data x", "plex, sonarr, My App"),
  "what docker run maps, a folder with a space in another one" => array("docker run -v \"$A/media/Ann's Films:/films\" x", "media/Ann's Films"),
  "a mount in quotes" => array("docker run --mount \"type=bind,source=$A/My App,target=/c\" x", "My App"),
  "a path with = or # behind it, and one before an escaped quote" => array("PAIR=\"$A/plex=/mnt/user/backup/plex\"\nsed 's#$A/sonarr#/config#' a\nsu -c \"bash -c \\\"ls $A/tautulli\\\"\"", "plex, sonarr, tautulli"),
  "a list of paths" => array("DIRS=($A/plex \"$A/My App\")\nMORE=\"$A/media/Ann's Films\n$A/sonarr\"", "plex, sonarr, My App, media/Ann's Films"),
  "a wildcard, a redirect and a comment" => array("rm -f $A/plex/logs/*.log 2>$A/sonarr/errors;  # see $A/tautulli", "plex, sonarr, tautulli"),
  "an option written onto its path" => array("tar -C$A/plex --exclude=$A/sonarr/logs -cf a.tar .", "plex, sonarr"),
  "a command in backticks, and a path as the key of a list" => array("SIZE=`du -s $A/plex`\ndeclare -A KEEP=([$A/sonarr]=7)", "plex, sonarr"),
  "slashes escaped, doubled and with a dot between" => array("sed -i 's/\\/mnt\\/user\\/appdata\\/plex/x/' a.conf\nls /mnt/user//appdata//sonarr\nrsync -aR /mnt/cache/./appdata/tautulli b", "plex, sonarr, tautulli"),
  "bytes that no text has" => array("echo \0\1\ncp $A/pl\0ex/a b", "plex"),
  "a list in braces" => array("rm -rf $A/{plex,sonarr/logs}/cache", "plex, sonarr"),
  "something added to a name, in braces" => array("mv $A/sonarr{,-old}", "sonarr, sonarr-old"),
  "a list in braces in another one" => array("rm -rf $A/{plex/{logs,cache},sonarr}", "plex, sonarr"),
  "a letter in square brackets" => array("du -s $A/[Pp]lex $A/[KL]*", "plex, Kodi"),
  "a part of a name and a wildcard" => array("du -s $A/binhex-* $A/My* $A/K* $A/Ann\\'s* $A/*1", "binhex-sab, My App, My App 2, Ann's App, Kodi, app1"),
  "a path that goes on on the next line, also one that ends as on Windows" => array("cp $A/\\\nplex/a b\nls $A/\\\r\nsonarr", "plex, sonarr"),
  "a command that goes on on the next lines, which end as on Windows" => array("tar czf a.tgz -C $A \\\r\n  plex \\\r\n  'My App'\r\n", "plex, My App"),
  "a folder in another one" => array("cp $A/media/bazarr/a b", "media/bazarr"),
  "folders named like the share, or that only start like it" => array("ls $A/appdata/a\nDEST=appdata-old\nls $A/\$DEST/a", "appdata, appdata-old"),
  "a folder in another one, with an apostrophe" => array("ls \"$A/media/Ann's Films/a\"", "media/Ann's Films"),
  "a folder in another one, with an apostrophe, in a command in quotes" => array("bash -c \"ls \\\"$A/media/Ann's Films\\\"\"", "media/Ann's Films"),
  "a folder in another one, with an apostrophe, escaped" => array("ls $A/media/Ann\\'s\\ Films/a", "media/Ann's Films"),
  "a path from the pool, the disks or / on" => array("cd /mnt/user && tar czf a.tgz appdata/plex \"appdata/My App\"\ncd /mnt\ndu -s cache/appdata/sonarr\ncd /\ndu -s mnt/user/appdata/tautulli", "plex, sonarr, tautulli, My App"),
  "a cd to the share" => array("cd $A && tar czf /mnt/user/backup/a.tgz plex ./sonarr/db 'My App'", "plex, sonarr, My App"),
  "a cd to the share, and names from a loop above it" => array("for app in plex sonarr; do\n  (cd \"$A/\" && tar czf /mnt/user/backup/\$app.tgz ./\$app) || exit 1\ndone", "plex, sonarr"),
  "a cd to the share in two steps" => array("cd /mnt/user\ncd appdata\ntar czf a.tgz plex", "plex"),
  "a cd with options" => array("cd -P -- \"$A\" || exit 1\ntar czf a.tgz plex", "plex"),
  "a cd in a command in quotes" => array("bash -c \"cd \\\"$A\\\" && tar czf a.tgz plex\"", "plex"),
  "a cd to the share, then one elsewhere: any name in the script" => array("cd $A\nls plex\ncd /mnt/user/films\nls sonarr", "plex, sonarr"),
  "a pushd to the share" => array("pushd $A > /dev/null\ntar czf a.tgz plex\npopd", "plex"),
  "a tar from the share, by its long option" => array("tar czf a.tgz --directory=$A ./plex", "plex"),
  "a tar from the share" => array("BASE=$A\ntar czf a.tgz -C \"\$BASE\" --exclude='plex/logs' My\\ App", "plex, My App"),
  "a tar from the share, its file behind that" => array("tar -C $A -cf all.tar .\ntar -C $A -czf \"b/\$(date +%F).tgz\" plex", "plex"),
  "a tar from the share, options with a value of their own in front" => array("tar -C $A --exclude '*.log' -X /boot/skip.txt --file /mnt/user/b/a.tgz -c plex", "plex"),
  "a tar from the share and from elsewhere" => array("tar czf a.tgz -C $A plex -C /mnt/user/films .", "plex"),
  "a tar from the share, whose name is in a variable" => array("SHARE=appdata\ntar -cC \"/mnt/user/\$SHARE\" plex | gzip > a.tgz", "plex"),
  "a tar in a function, and a default for the script's own argument" => array("BASE=\"\${1:-$A}\"\npack() { tar -C \"\$BASE\" -cf \"\$1.tar\" \"\$1\"; }\npack plex", "plex"),
  "a tar in a container that gets the share" => array("docker run -v $A:/source:ro -v /mnt/user/b:/b x tar czf /b/a.tgz /source/plex", "plex"),
  "a command in a container that gets the share by --mount" => array("docker run --mount type=bind,source=$A,target=/source x du -s /source/plex", "plex"),
  "a command in a container that gets the share by --mount=" => array("docker run --mount=type=bind,source=$A,target=/source x du -s /source/plex", "plex"),
  "an rsync that takes some folders along" => array("rsync -a --include='plex/***' --exclude='*' $A/ b", "plex"),
  "an rsync that takes some folders along, its options last" => array("rsync -a $A/ b --include='/sonarr/***' --exclude='*'", "sonarr"),
  "an rsync that takes some folders along, its options in a list" => array("OPTS=(-a --include   '/plex/***'\n  --include=\"My App/***\" \"--include\" \"/sonarr/***\" --exclude='*')\nrsync \"\${OPTS[@]}\" $A/ b", "plex, sonarr, My App"),
  "an rclone that takes some folders along" => array("rclone sync $A b: --filter '+ /plex/**' --filter '+ My App/**' --filter-from a.txt\ncat > a.txt <<-EOF\n\t+ /sonarr/**\n\t- *\n\tEOF", "plex, sonarr, My App"),
  "an rsync that reads which folders to take" => array("rsync -a -r --files-from=- $A/ b <<EOF\nplex\nMy App/db\nEOF", "plex, My App"),
  "an rsync that reads which folders to take, its options last" => array("echo '/sonarr/***' > a.txt\nrsync -a $A/ b --include-from=a.txt --exclude='*'", "sonarr"),
  "an rsync to a folder in the share that reads what to take" => array("du -s $A\necho plex > a.txt\nrsync -a --files-from=a.txt ./ $A/left/", "left"),
  "an rclone that takes some folders of another share along" => array("rclone sync /mnt/user/films b: --include '/plex/**'", ""),
  "a restore of the folders that fit a wildcard" => array("restic restore latest --target / --include \"$A/binhex-*\"", "binhex-sab"),
  "a variable in single quotes" => array("BASE='$A'\ncp \$BASE/plex/a b", "plex"),
  "a variable" => array("BASE=$A\ncp \$BASE/plex/a \"\${BASE}/sonarr/b\" \"\$BASE\"/tautulli", "plex, sonarr, tautulli"),
  "a variable that is called like the share" => array("appdata=\"$A\"\nappdata_dir=$A/\ncp \"\${appdata}/plex/a\" \"\${appdata%/}/sonarr/b\" \${appdata_dir}tautulli", "plex, sonarr, tautulli"),
  "a variable for a folder in the share" => array("DIR=\"$A/plex\"\nls \"\$DIR/left\"", "plex"),
  "variables set from one another" => array("POOL=/mnt/cache\nBASE=\$POOL/appdata\nSRC=\$BASE\nFROM=\$SRC\ncp \$FROM/plex/a b", "plex"),
  "a variable set from another one, both declared" => array("  export POOL='/mnt/cache'; echo\ndeclare -r BASE=\"\$POOL/appdata\" # fast\ncp \$BASE/plex/a b", "plex"),
  "a variable for the pool" => array("ls /mnt/\$POOL/appdata/plex \${POOL}appdata/sonarr \"\$POOL\"/appdata/left\nBASE=\"\${POOL}/appdata\"\nls \$BASE/tautulli", "plex, sonarr, tautulli, left"),
  "a variable for the share's name, and one for /mnt" => array("SHARE=appdata\nls /mnt/user/\$SHARE/plex\nMNT=/mnt\nls \$MNT/cache/appdata/sonarr", "plex, sonarr"),
  "a loop over shares" => array("for share in appdata domains; do rsync -a /mnt/user/\$share/plex b; done\nfor dir in \"$A\" \$(cat more.txt); do ls \"\$dir/sonarr\"; done", "plex, sonarr"),
  "a list of shares, filled one by one or grown" => array("FROM[0]='$A'\nTO+=('$A')\ncp \"\${FROM[0]}/plex/a\" \"\${TO[0]}/sonarr/b\"", "plex, sonarr"),
  "Unraid's own variable for the share" => array(". /boot/config/docker.cfg\ncp \"\${DOCKER_APP_CONFIG_PATH}plex/a\" b", "plex"),
  "Unraid's own setting for the share, read from its file" => array("BASE=\$(grep '^DOCKER_APP_CONFIG_PATH=' /boot/config/docker.cfg | cut -d'\"' -f2)\ncp \"\${BASE}plex/a\" b", "plex"),
  "a variable that ends in a slash" => array("BASE=\"$A/\"\ncp \${BASE}plex/a \"\${BASE%/}/sonarr/b\"", "plex, sonarr"),
  "a variable set anywhere on a line" => array("[ -d /mnt/user ] && BASE=$A\ncopy() { local n=1 TO=\$BASE; cp \$TO/plex/a b; }", "plex"),
  "a variable set from its own old value" => array("BASE=$A\nBASE=\"\$BASE/sonarr\"\nls \$BASE", "sonarr"),
  "a variable with a default" => array("BASE=\"\${BASE:-$A}\"\ncp \$BASE/plex/a b", "plex"),
  "a variable set by its default" => array(": \"\${BASE:=$A}\"\ncp \$BASE/plex/a b", "plex"),
  "a variable that an argument may replace, with a folder in the share" => array("DIR=\"\${1:-$A/plex}\"\ncp \$DIR/a b\ndocker restart sonarr", "plex"),
  "a variable that an argument may replace" => array("BASE=$A\nBASE=\"\${1:-\$BASE}\"\ncp \$BASE/plex/a b", "plex"),
  "a variable with another one as its default" => array("FROM=$A\nBASE=\"\${1:-\$FROM}\"\ncp \$BASE/plex/a b", "plex"),
  "a variable that is emptied in the end" => array("BASE=$A\ncp \$BASE/plex/a b\nBASE=\"\"", "plex"),
  "a function above the variable it uses" => array("copy() {\n  cp \"\$BASE/plex/a\" b\n}\nBASE=$A\ncopy", "plex"),
  "a variable below a search for another one" => array("grep -q 'TAG=' a.cfg\nBASE=$A\ncp \$BASE/plex/a 'b'", "plex"),
  "a variable for one name, and another name elsewhere" => array("APP=\"plex\"\nmkdir -p $A/\$APP/config\ndocker restart sonarr", "plex"),
  "a variable for a name in capitals, made small" => array("APP=PLEX\ndu -s $A/\${APP,,}", "plex"),
  "a variable for the name, one after the other" => array("APP=plex; du -s $A/\$APP\nAPP=\"sonarr\"; du -s $A/\$APP", "plex, sonarr"),
  "a variable with a space in the name, escaped" => array("APP=My\\ App\ndu -s \"$A/\$APP\"", "My App"),
  "a variable for a part of the name" => array("for app in sab nzbget; do du -s $A/binhex-\$app; done", "binhex-sab"),
  "names in paths elsewhere, while any name counts" => array("for app in plex; do cp -a $A/\$app \"\${BACKUP}/tautulli\"; done\nls /mnt/disk*/sonarr nas:/left \"/mnt/user/My App/b\" /root/.app2 /root/.xapp1", "plex, sonarr, tautulli, My App, left"),
  "a variable that counts up" => array("i=1\nwhile [ \$i -lt 3 ]; do du -s $A/app\$i; ((i++)); done", "app1, app2, appdata, appdata-old"),
  "a loop over names" => array("for app in plex \"My App\" Kodi gone \$1; do du -s \"$A/\$app\"; done", "plex, My App, Kodi"),
  "a loop over a list" => array("APPS=(\n  plex   # films (old)\n  \"sonarr\"\n)\nfor app in \"\${APPS[@]}\"; do du -s $A/\$app; done", "plex, sonarr"),
  "a loop over lines" => array("APPS=\"\nplex\nsonarr/logs\n\"\nfor app in \$APPS; do du -s $A/\$app; done", "plex, sonarr"),
  "a loop over lines written as \\n" => array("echo -e \"plex\\nsonarr\\tleft\" | while read app; do du -s $A/\$app; done", "plex, sonarr, left"),
  "a loop over the keys of a list" => array("declare -A KEEP=([plex]=7 [sonarr]=14)\nfor app in \"\${!KEEP[@]}\"; do du -s $A/\$app; done", "plex, sonarr"),
  "a list with a name with a dot, and a file's name" => array("for app in node.red; do tar czf sonarr.tgz -C $A \$app; done", "node.red"),
  "a list cut at its commas" => array("APPS=\"plex,My App\"\nfor app in \${APPS//,/ }; do du -s $A/\$app; done", "plex, My App"),
  "a list with more than names in it" => array("APPS=(\n  \"Plex|plex\"   # 1) films\n  \"TV|sonarr\"\n)\nfor app in \"\${APPS[@]}\"; do IFS='|' read -r title folder <<< \"\$app\"; du -s $A/\$folder; done", "plex, sonarr"),
  "a list filled one by one" => array("APPS[0]=plex\nAPPS[1]=sonarr\nfor app in \"\${APPS[@]}\"; do du -s $A/\$app; done", "plex, sonarr"),
  "a list that gets the share in front" => array("APPS=(plex sonarr)\ndu -s \"\${APPS[@]/#/$A/}\"", "plex, sonarr"),
  "a list that gets the share in front, its name in a variable" => array("SHARE=appdata\nAPPS=(plex sonarr)\ndu -s \"\${APPS[@]/#/\/mnt/user/\$SHARE/}\"", "plex, sonarr"),
  "a list below the loop that reads it" => array("while read -r app; do du -s \"$A/\$app\"; done <<EOF\nplex\nMy App\nEOF", "plex, My App"),
  "a list of 20,000 words" => array("APPS=\"" . implode("\n", range(1, 20000)) . "\nplex\"\nfor app in \$APPS; do du -s $A/\$app; done", "plex"),
  "names handed on to another command" => array("echo plex | xargs -I{} du -s $A/{}", "plex"),
  "names put into paths by printf" => array("printf \"$A/%s\\n\" plex | xargs du -s", "plex"),
  "names given to a function" => array("backup() { du -s $A/\$1; }\nbackup plex\nbackup 'My App'\ndu -s $A/*", "plex, My App"),
  "names given to a function, while the script's own argument has a default" => array("DAYS=\${1:-seven}\nbackup() { du -s $A/\$1; }\nbackup plex", "plex"),
  "a variable for the share, then for names" => array("for dir in $A /mnt/user/isos; do du -s \$dir; done\nfor dir in plex sonarr; do du -s $A/\$dir; done", "plex, sonarr"),
  "a name that a command makes" => array("TITLE=\"Plex \$2\"\ndu -s $A/`basename \"\$1\"`", "plex"),
  "a list that grows" => array("APPS=plex\nAPPS+=\" sonarr\"\nfor app in \$APPS; do du -s $A/\$app; done", "plex, sonarr"),
  "a ZFS dataset and its snapshots" => array("zfs snapshot cache/appdata/plex@\$(date +%F)\nFROM=\"cache/appdata\"\nsyncoid \"\$FROM/My App\" tank/old\nfor app in sab; do zfs destroy \$FROM/binhex-\$app@old; done", "plex, binhex-sab, My App"),
  "a script in Python" => array("#!/usr/bin/env python3\nBASE = '$A'\nfor app in ['plex', 'sonarr']:\n    print(f'{BASE}/{app}/a')", "plex, sonarr"),
  "a script in Python that joins its paths" => array("#!/usr/bin/env python3\nos.path.join('/mnt/user', 'appdata', 'plex')\nBASE = '$A'\nopen(BASE + '/sonarr/a')\nopen('{}/tautulli'.format(BASE))", "plex, sonarr, tautulli"),
  "a script in PHP" => array("#!/usr/bin/php -q\n<?php\n\$base = '$A/';\ncopy(\$base.'plex/a', 'b');\nexec(\"du -s \$base/sonarr\");", "plex, sonarr"),
  "a script in Python without the share in it" => array("#!/usr/bin/env python3\nprint('plex', '{$A}_old/plex')", ""),
  "a report put together line by line" => array("PAGE=\"<table>\"\n" . str_repeat("PAGE=\"\$PAGE<tr><td>" . str_repeat("x", 100) . "</td></tr>\"\n", 3000) . "cp $A/plex/a b", "plex"),
  "assignments without an end" => array(str_repeat("x=\"", 30000) . "\n" . str_repeat("x=", 30000) . "\ncp $A/plex/a b", "plex"),
  "the whole share, with one app stopped" => array("#!/bin/bash\ndocker stop plex\necho \"+ plex is next\"\nappdata=$A\nrsync -a --include='*/' --include='*.db' --exclude='*' \"\${appdata}/\" /mnt/user/backup/appdata/\ntar czf a.tgz -C /mnt/user appdata\ntar -C $A -czf \"a-\$(date).tgz\" .\ntar -C $A -xzf \"\$1\"\ntar -C $A --exclude 'plex/logs' -cf a.tar . --zstd\ntar -xf a.tar -C $A 2>/dev/null\ndocker start plex", ""),
  "each folder of the share in turn, with one app stopped" => array("docker stop plex\nfor dir in $A/*/ $A/[a-z0-9]*; do tar czf \"b/\${dir#$A/}.tgz\" \"\$dir\"; done\ndocker start plex", ""),
  "the whole share" => array("ls $A\nls plex\nBASE=$A\ncp -a $A/. /mnt/user/backup\nzfs snapshot -r cache/appdata@old\ntar czf a.tgz -C $A . && tar czf b.tgz --directory=\$BASE ./\ntar -C $A -cf c.tar *\ncp -r $A \"\$BASE\" \$BASE/ /mnt/user/backup\nfor app in \$BASE/*; do du -s $A/* $A/*/logs; done", ""),
  "a name only known as it runs" => array("read app\ndu -s $A/\$app \"$A/\$(id)\" $A/`id`\nls /mnt/user/films", ""),
  "folders elsewhere" => array("cp /mnt/user/media/plex/a /mnt/disks/usb/appdata/sonarr\nls $A-old/tautulli {$A}left/a /mnt/user/my-appdata/plex\nDEST=/mnt/user/backup\nls \$DEST/appdata/plex nas:/volume1/appdata/plex", ""),
);
foreach ( array("\$1", "*", "?", "{a,b}", "%s", "[ab]") as $rest ) {
  $shapes["in another folder, a name that goes on in $rest: any folder in that"] = array("ls $A/media/baz$rest/a", "media/bazarr, media/jackett, media/Ann's Films");
  if ( $rest !== "[ab]" ) $shapes["in another folder, a name with a space that goes on in $rest: any folder in that"] = array("ls \"$A/media/Ann's Fi$rest/a\"", "media/bazarr, media/jackett, media/Ann's Films");
}
$named = function($text) use ($there) {
  $paths = appdataCleanupNgNamedPaths($text, array_unique(array_map(function($folder) { return explode("/", $folder)[0]; }, $there)));
  $inUse = appdataCleanupNgInUse(array(array("name" => "a script", "paths" => $paths)));
  $share = appdataCleanupNgAppdataRoots()[0];
  return implode(", ", array_filter($there, function($folder) use ($share, $inUse) { return appdataCleanupNgUsedBy(appdataCleanupNgPathViews("$share/$folder"), $inUse) !== null; }));
};
foreach ( $shapes as $shape => list($text, $expected) ) check("script: $shape", $named($text) === $expected, $named($text));
// The share may be anywhere: some of these ways again, with SHARE, the folder ABOVE it and its NAME
$shapes = array(
  "through a pool" => "cp \"/mnt/fast/BELOW/plex/a\" b",
  "in a variable" => "BASE=\"SHARE\"\ncp \"\$BASE/plex/a\" b",
  "without quotes" => "cp ESCAPED/plex/a b",
  "its name in a variable" => "DIR=\"NAME\"\nls \"ABOVE/\$DIR/plex/a\"",
  "above it in a variable, and a loop" => "BASE=\"ABOVE/\"\nfor app in plex; do cp \"\$BASE/NAME/\$app/a\" b; done",
  "after a cd to the folder above" => "cd \"ABOVE\"\ntar czf a.tgz \"NAME/plex\"",
  "after a cd to it" => "cd \"ABOVE\" && cd \"NAME\"\ntar czf a.tgz plex",
  "its dataset" => "zfs snapshot \"fast/BELOW/plex@old\"",
);
foreach ( array("/mnt/user/docker/appdata", "/mnt/disks/ssd/appdata", "/mnt/user/App Data", "/mnt/nvme-1/app.data") as $share ) {
  dockerCfg($share);
  foreach ( $shapes as $shape => $text ) {
    $text = strtr($text, array("SHARE" => $share, "ESCAPED" => str_replace(" ", "\\ ", $share), "ABOVE" => dirname($share), "NAME" => basename($share), "BELOW" => explode("/", $share, 4)[3]));
    check("script: $share $shape", $named($text) === "plex", $named($text) . " in " . $text);
  }
}
dockerCfg($A);

// Which folders are listed, and what each row sends back: path as shown => app, size and the paths of its box and links
$rows = function() use ($scanAll) {
  $dom = new DOMDocument();
  @$dom->loadHTML('<?xml encoding="utf-8"?>' . post($scanAll, array()));
  $page = new DOMXPath($dom);
  $rows = array();
  foreach ( $page->query("//div[@class='acng-row']") as $item ) {
    $get = function($what) use ($page, $item) { return $page->query(".//$what", $item)->item(0)->textContent; };
    $rows[$get("*[@class='acng-path']")] = array("app" => $get("*[@class='acng-app']"), "size" => $get("*[@class='acng-size']"),
      "box" => $get("input/@value"), "browse" => $get("*[@class='acng-browse']/@data-path"), "ignore" => $get("*[@class='acng-ignore']/@data-path"));
  }
  return $rows;
};
$templates = function($apps) use ($tpl) {   // app => its mappings, container side => host side
  wipe($tpl);
  foreach ( $apps as $app => $maps ) put("$tpl/my-$app.xml", template($app, implode("", array_map(function($target, $host) { return cfg("Path", $target, $host); }, array_keys($maps), $maps))));
};
dockerCfg($A);
$cases = array(   // what => folders there, apps, and the rows: path => app
  "two apps in one group folder" => array(array("media/bazarr", "media/jackett"), array("bazarr" => array("/config" => "$A/media/bazarr"), "jackett" => array("/config" => "$A/media/jackett")),
    array("$A/media/bazarr" => "bazarr", "$A/media/jackett" => "jackett")),
  "a name that starts with another's" => array(array("plex", "plex-meta"), array("plex" => array("/config" => "$A/plex"), "plex-meta" => array("/config" => "$A/plex-meta")), array("$A/plex-meta" => "plex-meta", "$A/plex" => "plex")),
  "a folder of three apps goes by the first whose own it is" => array(array("shared"), array("a" => array("/x" => "$A/shared"), "b" => array("/config" => "$A/shared"), "c" => array("/config" => "$A/shared")), array("$A/shared" => "b")),
  "or, when it is nobody's own, by the first" => array(array("shared"), array("a" => array("/x" => "$A/shared"), "b" => array("/y" => "$A/shared")), array("$A/shared" => "a")),
  "one folder by two paths" => array(array("x"), array("app" => array("/config" => "/mnt/cache/appdata/x/", "/data" => "$A/x")), array("$A/x/" => "app")),
  "an app's own folder, not the one in it that it maps too" => array(array("plex/transcode"), array("plex" => array("/config" => "$A/plex", "/transcode" => "$A/plex/transcode")), array("$A/plex" => "plex")),
  "nor one in it that another app maps" => array(array("qbit/scripts", "radarr"), array("qbit" => array("/config" => "$A/qbit"), "radarr" => array("/scripts" => "$A/qbit/scripts", "/config" => "$A/radarr")), array("$A/qbit" => "qbit", "$A/radarr" => "radarr")),
  "nor one beside another app's own that it only borrows" => array(array("kometa/config", "kometa/assets", "cards"), array("cards" => array("/config" => "$A/cards", "/assets" => "$A/kometa/assets"), "kometa" => array("/config" => "$A/kometa/config")),
    array("$A/cards" => "cards", "$A/kometa/config" => "kometa")),
  "it borrows nothing where it has its own too" => array(array("media/bazarr", "media/subs", "media/x"), array("bazarr" => array("/config" => "$A/media/bazarr"), "x" => array("/config" => "$A/media/x", "/subs" => "$A/media/subs")),
    array("$A/media/bazarr" => "bazarr", "$A/media/x" => "x", "$A/media/subs" => "x")),
  "nor beside an own folder that is gone" => array(array("kometa/assets"), array("cards" => array("/assets" => "$A/kometa/assets"), "kometa" => array("/config" => "$A/kometa/config")), array("$A/kometa/assets" => "cards")),
  "a folder with another app's own in it isn't a row yet" => array(array("media/bazarr", "tv/sonarr"), array("media" => array("/config" => "$A/media", "/tv" => "$A/tv"), "bazarr" => array("/config" => "$A/media/bazarr"), "sonarr" => array("/config" => "$A/tv/sonarr")),
    array("$A/media/bazarr" => "bazarr", "$A/tv/sonarr" => "sonarr")),
  "a folder that is gone isn't a row, nor is a hidden one" => array(array("left", ".Recycle.Bin"), array("gone" => array("/config" => "$A/gone")), array("$A/left" => "left")),
  "a path that is gone hides neither the folder it was in nor the one of that name on another pool" => array(array("plex", "web"), array("plex" => array("/config" => "/mnt/old/appdata/plex"), "web" => array("/config" => "$A/web/config")),
    array("$A/plex" => "plex", "$A/web" => "web")),
  "nor what another mapping names" => array(array("x"), array("a" => array("/config" => "/mnt/old/appdata/x"), "b" => array("/data" => "$A/x")), array("$A/x" => "b")),
  "a name with a control character isn't offered: a delete refuses it" => array(array("left", "tab\there"), array(), array("$A/left" => "left")),
  "a template without a name" => array(array("x"), array("" => array("/config" => "$A/x")), array("$A/x" => "")),
  "a mapping without its container side isn't one" => array(array("half"), array("half" => array("" => "$A/half")), array("$A/half" => "half")),
);
foreach ( $cases as $what => $case ) {
  wipe($A);
  foreach ( $case[0] as $folder ) put("$A/$folder/db", "x");
  put("$A/notes.txt", "x");   // never a row
  $templates($case[1]);
  $list = array_map(function($row) { return $row["app"]; }, $rows());
  check("list: $what", $list === $case[2], json_encode($list));
}
foreach ( array("config", "assets") as $folder ) put("$A/kometa/$folder/db", "x");
$templates(array("cards" => array("/assets" => "$A/kometa/assets"), "kometa" => array("/config" => "$A/kometa/config")));
$list = scan(array("kometa" => "$A/kometa/config:/config"), "yes");
check("list: nor is a borrowed one while the app it is beside is installed", ! preg_grep("#kometa#", $list), json_encode($list));
wipe($A);
put("$A/default/db", "x");
$templates(array("app" => array("/config" => "")));
file_put_contents("$tpl/my-app.xml", str_replace('Default=""', "Default=\"$A/default\"", file_get_contents("$tpl/my-app.xml")));
$list = $rows();
check("list: a path left blank is its default, as Unraid maps it", ( $list["$A/default"]["app"] ?? "" ) === "app", json_encode($list));

// A link is never offered or followed, unless it is the appdata share itself (Unraid's exclusive shares)
$delete = function($path) { return post(array("action" => "deleteAppdata", "folders" => array($path)), array()); };
wipe($A);
put("/mnt/tank/appdata/real/deep/db", "x");
symlink("/mnt/tank/appdata", $A);
symlink("$A/real", "$A/alias");
symlink("/mnt/user/other", "$A/films");
put("/mnt/user/other/film.mkv", "x");
$templates(array("alias" => array("/config" => "$A/alias"), "deep" => array("/config" => "$A/alias/deep")));
$list = array_keys($rows());
check("link: only the real folder is offered", $list === array("$A/real"), json_encode($list));
foreach ( array("alias" => "/mnt/tank/appdata/real", "alias/deep" => "/mnt/tank/appdata/real/deep", "films" => "/mnt/user/other") as $name => $target ) {
  $reply = $delete("$A/$name");
  check("link: a delete of $name is refused", is_file("$A/real/deep/db") && is_file("/mnt/user/other/film.mkv") && strpos($reply, "A link on this path leads to $target,") !== false, $reply);
}
$refusals = array("" => "(empty path)\nThe page sent an empty path", "$A/real\n" => "(invalid path)\nThe page sent a path with control characters", "$A/gone" => "$A/gone\nAlready gone",
  "/mnt/user/other" => "/mnt/user/other\nOutside the appdata share", $A => "$A\nOutside the appdata share", "$A/real/.." => "$A/real/..\nOutside the appdata share");
foreach ( $refusals as $path => $reason ) {
  $reply = $delete($path);
  check("delete: " . json_encode($path) . " is refused, saying why", is_file("$A/real/deep/db") && is_file("/mnt/user/other/film.mkv") && strpos($reply, "refused 1 of 1:\n$reason") === 0, $reply);
}
$line = logged(function() use (&$reply, $delete, $A) { $reply = $delete("$A/real"); });
clearstatcache();
check("link: a folder goes when only the share is a link, and the log says where it was", $reply === "deleted" && ! file_exists("/mnt/tank/appdata/real") && is_link($A) && strpos($line, "deleted folder /mnt/tank/appdata/real\n") !== false, $reply . $line);
unlink($A);
put("/mnt/tank/other/real/db", "x");
symlink("/mnt/tank/other", $A);
$list = $rows();
$reply = $delete("$A/real");
check("link: nothing goes when the share is a link to a folder that isn't appdata", $list === array() && is_file("/mnt/tank/other/real/db") && strpos($reply, "A link on this path leads to /mnt/tank/other/real,") !== false, json_encode($list) . $reply);
unlink($A); wipe("/mnt/tank/other"); wipe("/mnt/tank/appdata"); wipe("/mnt/user/other");

// A template that names the cache pool: its row, with size, tree and delete, is about the whole folder, so through /mnt/user, unless
// that pool is left out of the user shares or there is no /mnt/user
$pooled = "/mnt/cache/appdata/pooled";
$templates(array("pooled" => array("/config" => $pooled)));
foreach ( array("yes" => "$A/pooled", "no" => $pooled) as $shared => $goes ) {
  put("/usr/local/emhttp/state/disks.ini", "[\"disk1\"]\nname=\"disk1\"\nshareEnabled=\"yes\"\n[\"cache\"]\nname=\"cache\"\nshareEnabled=\"$shared\"\n");
  put("$A/pooled/in the share.bin", str_repeat("x", 90000));
  put("$pooled/on the pool.bin", "x");
  $row = $rows()[$goes] ?? array("size" => "", "browse" => "", "box" => "");
  $size = appdataCleanupNgFormatBytes((int)shell_exec("du -sb '$goes'"));
  check("pool, in the user shares: $shared: a row's size is that of what goes", $row["size"] === $size, "$size " . json_encode($row));
  $tree = post(array("root" => $row["browse"], "dir" => $row["browse"]), array(), "tree.php");
  check("pool, in the user shares: $shared: so is its tree", strpos($tree, $shared === "yes" ? ">in the share.bin</a>" : ">on the pool.bin</a>") !== false && substr_count($tree, "<li") === 1, $tree);
  $reply = $delete($row["box"]);
  clearstatcache();
  check("pool, in the user shares: $shared: and only that goes", $reply === "deleted" && file_exists("$A/pooled") === ( $shared === "no" ) && file_exists($pooled) === ( $shared === "yes" ), $reply);
}
unlink("/usr/local/emhttp/state/disks.ini");
put("$pooled/on the pool.bin", "x");
wipe("/mnt/user");
dockerCfg("/mnt/cache/appdata");
@mkdir("/mnt/cache/appdata/unsaved");
$reply = post($scanAll, array());
$list = array_map(function($row) { return $row["app"]; }, $rows());
check("no user shares: the folders on the pool are listed", $list === array("/mnt/cache/appdata/pooled" => "pooled", "/mnt/cache/appdata/unsaved" => "unsaved") && strpos($reply, "its folder is still there: /mnt/cache/appdata/pooled<") !== false, json_encode($list));
$reply = $delete("/mnt/cache/appdata/pooled");
clearstatcache();
check("no user shares: and can be deleted", $reply === "deleted" && ! file_exists("/mnt/cache/appdata/pooled"), $reply);
put("$pooled/on the pool.bin", "x");
$row = $rows()[$pooled];
put("$A/pooled/in the share.bin", "x");   // the shares are turned on while the page is open
$reply = $delete($row["box"]);
clearstatcache();
check("no user shares: only what the page showed goes when they are turned on while it is open", $reply === "deleted" && ! file_exists($pooled) && is_file("$A/pooled/in the share.bin"), $reply);
wipe("/mnt/cache"); wipe("/mnt/user"); wipe($tpl);
dockerCfg($A);

// Ignored: that folder, what is in it and what it is in are neither offered nor deleted
foreach ( array("media/bazarr/logs", "media/jackett") as $folder ) put("$A/$folder/db", "x");
$templates(array("bazarr" => array("/config" => "$A/media/bazarr"), "jackett" => array("/config" => "$A/media/jackett"), "loki" => array("/logs" => "$A/media/bazarr/logs")));
$reply = post(array("action" => "ignorePath", "path" => $rows()["$A/media/bazarr"]["ignore"] ?? ""), array());
$line = logged(function() use (&$list, $rows) { $list = array_keys($rows()); });
check("ignore: its row goes, and none comes for the folder in it; the one beside it stays", $reply === "ok" && $list === array("$A/media/jackett"), $reply . json_encode($list));
check("ignore: the log says the list held a folder back", strpos($line, "also_in_use_by=The ignore list, offered=1,") !== false, $line);
wipe($tpl);
check("ignore: the folder it is in isn't offered once no template names it", $rows() === array(), json_encode($rows()));
foreach ( array("media", "media/bazarr", "media/bazarr/logs") as $folder ) {
  $reply = $delete("$A/$folder");
  check("ignore: a delete of $folder is refused", is_file("$A/media/bazarr/logs/db") && strpos($reply, "$A/media/bazarr is on the ignore list") !== false, $reply);
}
file_put_contents($ignoreList, "$A/media\n");
dockerCfg("$A/media");   // Unraid's appdata location moved into the ignored folder
$list = scan(array(), "yes");
check("ignore: the appdata share itself on the list holds nothing back, and isn't named as a mount", $list === array($noApps, $several, "$A/media/bazarr", "$A/media/jackett"), json_encode($list));
unlink($ignoreList);
dockerCfg($A);

// A row's own box and links reach its own folder, whatever its name: neither a "+" or "%41" read as a code nor a byte
// that isn't UTF-8 may turn into another folder (the one after the =>)
wipe($A);
$names = array("notepad++" => "notepad", "a%41b" => "aAb", "caf\xE9" => "caf", "it's $(x) & `y`" => "it");
foreach ( $names as $odd => $other ) { put("$A/$odd/db", str_repeat("x", 90000)); put("$A/$other/db", "x"); }
$reply = post(array("action" => "deleteAppdata", "paths" => array("$A/a%41b")), array());
check("name: a page from before the update sent $A/a%41b as it is, so its delete is refused", is_file("$A/aAb/db") && is_file("$A/a%41b/db") && $reply === "This page is out of date.\nWhat to do: Reload the page, then try again.", $reply);
foreach ( $names as $odd => $other ) {
  $shown = "$A/" . str_replace("\xE9", "\u{FFFD}", $odd);
  $list = $rows();
  $row = $list[$shown] ?? array("size" => "", "box" => "", "ignore" => "");
  check("name: $shown shows its own size", $row["size"] !== "" && isset($list["$A/$other"]) && $row["size"] !== $list["$A/$other"]["size"], json_encode($row));
  check("name: $shown is what its row is called", ( $row["app"] ?? "" ) === substr($shown, strlen("$A/")), json_encode($row));
  $reply = post(array("action" => "ignorePath", "path" => $row["ignore"]), array());
  $list = $rows();
  check("name: $shown is ignored, and only that", $reply === "ok" && ! isset($list[$shown]) && isset($list["$A/$other"]), $reply . json_encode(array_keys($list)));
  $page = post($scanAll, array());
  check("name: $shown is what the ignored row says", strpos($page, "<span class='acng-ipath'>" . htmlspecialchars($shown, ENT_QUOTES) . "</span>") !== false, $page);
  $reply = post(array("action" => "unignorePath", "path" => preg_match("/class='acng-unignore' data-path='([^']*)'/", $page, $m) ? $m[1] : ""), array());
  check("name: $shown is offered again", $reply === "ok" && isset($rows()[$shown]), $reply);
  $line = logged(function() use (&$reply, $delete, $row) { $reply = $delete($row["box"]); });
  clearstatcache();
  check("name: $shown is deleted, and only that", $reply === "deleted" && ! file_exists("$A/$odd") && is_file("$A/$other/db"), $reply);
  check("name: $shown has its exact name in the log", strpos($line, "deleted folder $A/$odd\n") !== false, $line);
}

// rm stops part-way: the reply says so, and the row that stays shows the size of what is left
put("$A/busy/keep/db", "x");
put("$A/busy/keep/big.bin", str_repeat("x", 90000));
$size = $rows()["$A/busy"]["size"] ?? "";
put("/tmp/acng-bin/rm", "#!/bin/sh\n" . trim((string)shell_exec("command -v rm")) . " -f \"\$2/keep/big.bin\"\necho \"rm: cannot remove '\$2/keep/db': Device or resource busy\"\nexit 1\n");
chmod("/tmp/acng-bin/rm", 0755);
$line = logged(function() use (&$reply, $delete, $A) { $reply = $delete("$A/busy"); });
unlink("/tmp/acng-bin/rm");
$left = $rows()["$A/busy"]["size"] ?? "";
check("delete: one that stops part-way says so, and the size is measured again", strpos($reply, "refused 0 of 1:\n$A/busy\nNot fully deleted.\n- rm: cannot remove") === 0 && $size !== "" && $left !== "" && $left !== $size, "$reply $size $left");
check("delete: and the log doesn't call it deleted", strpos($line, "refused/failed delete: $A/busy Not fully deleted.") !== false && strpos($line, "deleted folder") === false, $line);
wipe($A);

// The tree under a row, through the real tree.php: each item's attributes, its link and its text, or the one note
dockerCfg($A);
$tree = function($dir, $root = null) use ($A) {
  $dom = new DOMDocument();
  @$dom->loadHTML('<?xml encoding="utf-8"?>' . post(array("root" => rawurlencode($root ?? "$A/tree"), "dir" => rawurlencode($dir)), array(), "tree.php"));
  $items = array();
  foreach ( $dom->getElementsByTagName("li") as $li ) {
    $item = array();
    foreach ( array_merge(array($li), iterator_to_array($li->getElementsByTagName("a"), false)) as $node ) foreach ( $node->attributes as $attribute ) $item[] = $attribute->name . "=" . $attribute->value;
    $items[] = implode(" ", array_merge($item, array($li->textContent)));
  }
  return $items;
};
$odd = "x.' onmouseover='alert(1)";   // a container picks its own file names
foreach ( array("app10", "App2", ".Recycle.Bin") as $folder ) @mkdir("$A/tree/$folder", 0755, true);
foreach ( array("App2/a.log", "b.YML", "<b>", $odd) as $file ) put("$A/tree/$file", "x");
foreach ( array("/mnt/user/other/<i>/film.mkv", "/mnt/tank/appdata/tree/App2/a.log", "/mnt/user0/appdata/tree/App2/a.log") as $file ) put($file, "x");
$links = array("array" => "/mnt/user0/appdata/tree/App2", "Dead.log" => "missing", "film" => "/mnt/user/other/<i>/film.mkv", "in" => "App2", "null" => "/dev/null",
  "out" => "../../other/<i>", "pool" => "/mnt/tank/appdata/tree/App2", "<u>" => "../treehouse");
@mkdir("$A/treehouse", 0755);
foreach ( $links as $link => $target ) symlink($target, "$A/tree/$link");
$row = function($class, $name) use ($A) { return "class=$class href=# rel=" . implode("/", array_map("rawurlencode", explode("/", "$A/tree/$name"))) . " " . basename($name); };
$dir = "directory collapsed";
$items = $tree("$A/tree");
$expected = array($row($dir, ".Recycle.Bin/"), "class=$dir <u> (a link: the files in $A/treehouse stay)", $row($dir, "App2/"), $row($dir, "app10/"), $row($dir, "array/"), $row($dir, "in/"),
  "class=$dir out (a link: the files in /mnt/user/other/<i> stay)", $row($dir, "pool/"),
  $row("file ext_", "<b>"), $row("file ext_yml", "b.YML"), $row("file ext_log", "Dead.log"), "class=file ext_ film (a link: /mnt/user/other/<i>/film.mkv stays)",
  $row("file ext_", "null"), $row("file ext_onmouseoveralert1", $odd));
check("tree: every entry of the folder, folders first, names only as text; a link to a file or folder outside it names what stays and can't be opened", $items === $expected, json_encode($items));
foreach ( array("App2", "in", "pool", "array") as $name ) {
  $items = $tree("$A/tree/$name/");
  check("tree: $name opens", $items === array($row("file ext_log", "$name/a.log")), json_encode($items));
}
// A name that isn't UTF-8 opens too, from the page's own link to it: the browser can't hold it as it is
put("$A/tree/App2/caf\xE9/m\xFCsli.txt", "found");
$item = $tree("$A/tree/App2/")[0];
$items = $tree(rawurldecode(preg_match('/ rel=(\S+) /', $item, $m) ? $m[1] : ""));
$reply = post(array("action" => "peekFile", "path" => preg_match('/ rel=(\S+) /', $items[0], $m) ? $m[1] : ""), array());
check("tree: a folder and a file whose names aren't UTF-8 open", substr($items[0], -12) === " m\u{FFFD}sli.txt" && strpos($reply, "found</pre>") !== false, json_encode($items) . $reply);
wipe("$A/tree/App2/caf\xE9");
// So does a row's folder, from the row's own browse link
put("$A/caf\xE9 50% 'off'/in a row.txt", "x");
$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?>' . post($scanAll, array()));
$opened = "";
foreach ( (new DOMXPath($dom))->query("//a[@class='acng-browse']/@data-path") as $link ) $opened .= post(array("root" => $link->value, "dir" => $link->value), array(), "tree.php");
check("browse: a row's link opens its folder", strpos($opened, ">in a row.txt</a>") !== false, $opened);
wipe("$A/caf\xE9 50% 'off'");
$gone = array("This folder is gone or can't be read. Reload the page.");
$notes = array("$A/tree/app10/" => array("This folder is empty"), "$A/tree/missing/" => $gone, "$A/tree/b.YML" => $gone, "$A/tree/out/" => $gone, "$A/treehouse" => $gone,
  "$A/tree/App2/\0" => $gone, "$A/tree/../../other" => $gone, "/mnt/user/other" => $gone, "/" => $gone, "" => $gone);
foreach ( $notes as $dir => $note ) {
  $items = $tree($dir);
  check("tree: '" . addcslashes($dir, "\0") . "' shows only a note", $items === $note, json_encode($items));
}
foreach ( array("/mnt/user", "$A/tree/out") as $top ) {
  $items = $tree("$A/tree/out/", $top);
  check("tree: a row outside appdata, or a link to there ($top), shows nothing of it", $items === $gone, json_encode($items));
}

// A file's preview, through the real exec.php: what a file holds shows as text, and a refused one shows only the reason
$peek = function($name, $body = null) use ($A) {   // each innermost element of the reply with its text
  if ( $body !== null ) {
    put("$A/tree/$name", $body);
    touch("$A/tree/$name", gmmktime(8, 5, 0, 1, 2, 2026));
  }
  $dom = new DOMDocument();
  @$dom->loadHTML('<?xml encoding="utf-8"?>' . post(array("action" => "peekFile", "path" => rawurlencode("$A/tree/$name")), array()));
  $parts = array();
  foreach ( (new DOMXPath($dom))->query("//body//*[not(*)]") as $part ) $parts[] = $part->nodeName . ": " . $part->textContent;
  return $parts;
};
$changed = "span: changed 2026-01-02 08:05";
$parts = $peek("page.html", "\n<script>alert(1)</script> & <b title='x'>caf\xE9</b>\n");
check("preview: a text file shows as text, markup and all", $parts === array("span: 51 B", $changed, "pre: \n\n<script>alert(1)</script> & <b title='x'>caf\u{FFFD}</b>\n"), json_encode($parts));   // a browser drops the first newline in a <pre>
$parts = $peek("app.db", "SQLite\0<b>x</b>");
check("preview: a binary file shows no content", $parts === array("span: Binary file, no preview", "span: 15 B", $changed), json_encode($parts));
$parts = $peek("blank.log", "");
check("preview: an empty file says so", $parts === array("span: Empty file", $changed), json_encode($parts));
foreach ( array("film", "out/film.mkv", "out", "in", "Dead.log", "null") as $name ) {
  $parts = $peek($name);
  check("preview: '$name', a link to a file outside appdata, to a folder, to a device or to nothing, is refused", $parts === array("div: This file can't be shown."), json_encode($parts));
}

// A delete takes a link and leaves what it points to; a hard link's file stays under its other name
link("/mnt/user/other/<i>/film.mkv", "$A/tree/hardlink.mkv");
$reply = post(array("action" => "deleteAppdata", "folders" => array("$A/tree")), $media);
clearstatcache();
check("delete: a folder goes with its links, not what they point to", $reply === "deleted" && ! file_exists("$A/tree") && @file_get_contents("/mnt/user/other/<i>/film.mkv") === "x" && is_dir("$A/treehouse"), $reply);

// Deleting a folder that is a ZFS dataset. zfs is fake-zfs.php, and the plugin a copy that reads the processes and mounts beside its pool
unlink("$plugins/appdata.cleanup.ng");
shell_exec("cp -r " . escapeshellarg(dirname($helpers, 2)) . " $plugins/appdata.cleanup.ng");
foreach ( glob("$plugins/appdata.cleanup.ng/include/*.php") as $file ) put($file, str_replace('"/proc', '"/tmp/acng-pool/proc', file_get_contents($file)));
copy(__DIR__ . "/fake-zfs.php", "/tmp/acng-bin/zfs");
$proc = "/tmp/acng-pool/proc";
$app = "cache/appdata/app";
$pool = function($differs) use ($app, $proc) {   // app with db in it, a snapshot of each, and apple beside it, except for what $differs
  wipe("/tmp/acng-pool"); wipe("/mnt/cache");
  mkdir("/mnt/cache/appdata", 0755, true);
  put("$proc/self/mountinfo", "36 25 0:30 / /mnt/cache rw shared:1 - zfs cache rw\n");
  $sets = array_replace(array($app => array(), "$app@monday" => array(), "$app/db" => array(), "$app/db@monday" => array(), "cache/appdata/apple" => array()), $differs);
  foreach ( $sets as $name => $set ) {
    $sets[$name] += strpos($name, "@") ? array("type" => "snapshot", "mountpoint" => "-", "mounted" => "-", "clones" => "-", "userrefs" => 0) : array("type" => "filesystem", "mountpoint" => "/mnt/$name", "mounted" => "yes", "clones" => "-", "userrefs" => "-");
    if ( $sets[$name]["type"] === "filesystem" ) put("/tmp/acng-pool/" . md5($name) . "/data", "x");
  }
  put("/tmp/acng-pool/zfs.json", json_encode($sets));
  foreach ( $sets as $name => $set ) if ( $set["type"] === "filesystem" ) exec("zfs mount " . escapeshellarg($name));
  foreach ( array_reverse($sets) as $name => $set ) if ( $set["mounted"] === "no" ) exec("zfs unmount " . escapeshellarg($name));
  foreach ( $sets as $name => $set ) if ( isset($set["browsed"]) ) file_put_contents("$proc/self/mountinfo", "55 50 0:55 / /mnt/" . str_replace("@", "/.zfs/snapshot/", $name) . " rw - zfs $name ro\n", FILE_APPEND);
};
$process = function($pid, $program, $open = "", $container = "", $follows = false) use ($proc) {   // a container has its own copy of the mounts, at /all. One of its processes with a root of its own sees only www
  put("$proc/$pid/comm", "$program\n");
  put("$proc/$pid/cgroup", "0::/" . ( $container === "" ? "" : "docker/" . str_repeat($container, 64) ) . "\n");
  if ( $container === "" ) symlink("../self/mountinfo", "$proc/$pid/mountinfo");
  else put("$proc/$pid/mountinfo", isset($open["root"]) ? "70 60 0:70 / /www rw - zfs cache/appdata/www rw\n" : str_replace(" /mnt/cache/appdata/", " /all/", file_get_contents("$proc/self/mountinfo")));
  foreach ( array("ns", "fd", "map_files") as $folder ) mkdir("$proc/$pid/$folder");
  symlink("mnt:[$container]", "$proc/$pid/ns/mnt");
  foreach ( array_filter((array)$open) as $link => $path ) symlink($path, "$proc/$pid/" . ( $link ?: "fd/4" ));
  if ( $follows ) touch("$proc/$pid/follows");
};
$pooled = function() { return (string)shell_exec("zfs list -H -t all -o name,mounted"); };
$docker = array("/containers/" . str_repeat("a", 64) . "/json" => '{"Name":"/filezilla"}', "/containers/" . str_repeat("b", 64) . "/json" => '{"Name":"/krusader"}');
$open = array("$app/db" => array("open" => true));
$has = "has this folder open.\nWhat to do: Stop it, then try again.";
$outside = function($what) use ($app) { return "Not destroyed: zfs destroy -r would also destroy these, which are outside this folder.\n- $what\nWhat to do: Check them with zfs list -t all -r $app, destroy or move them yourself, then try again."; };
$unread = "Not destroyed: what is in this ZFS dataset could not be checked.\nWhat to do: Try again, or check it with zfs list -t all -r $app.";
$cases = array(   // what is there => how the pool differs, what runs, and what the page says of the folder: null when it is gone
  "nothing uses it" => array(array(), array(), null),
  "it has a mountpoint of its own" => array(array($app => array("own" => true)), array(), null),
  "one of its snapshots was looked at" => array(array("$app@monday" => array("browsed" => true)), array(), null),
  "a container that follows the server's mounts has them all" => array(array(), array(array(8, "java", "", "a", true)), null),
  "a program has a file open" => array($open, array(array(7, "bash", "/mnt/cache/appdata/app/db/data"), array(8, "java", "/mnt/cache/appdata/app/db/data", "a"), array(9, "cat", "/mnt/cache/appdata/apple/data")), "bash (process 7) $has"),   // to java that path is a file of its own
  "more programs than fit have it open" => array($open, array(array(6, "bash", array("cwd" => "/mnt/cache/appdata/app/db")), array(7, "cat", "/mnt/cache/appdata/app/db/data"), array(8, "tool", array("exe" => "/mnt/cache/appdata/app/db/data")), array(9, "sshd", array("root" => "/mnt/cache/appdata/app")), array(5, "python3", array("map_files/a-b" => "/mnt/cache/appdata/app/db/data"))),
    "python3 (process 5), bash (process 6), cat (process 7) and 2 more have this folder open.\nWhat to do: Stop them, then try again."),
  "a container that follows the server's mounts has a file open" => array($open, array(array(8, "java", "/all/app/db/data", "a", true)), "filezilla $has"),
  "containers have their own copy of the mounts" => array(array(), array(array(7, "java", "", "a"), array(8, "sh", "", "a"), array(9, "node", "", "b")), "filezilla and krusader have this folder open.\nWhat to do: Stop them, then try again."),
  "one process of the container is locked into a folder of it" => array(array(), array(array(10, "sftp", array("root" => "/home/web"), "a"), array(8, "sshd", "", "a")), "filezilla $has"),
  "Docker doesn't know the container's name" => array(array(), array(array(8, "java", "", "c")), "A container $has"),
  "it is open through a share" => array($open, array(array(7, "shfs", "/mnt/cache/appdata/app/db/data"), array(9, "smbd[10.0.0.2", "/mnt/cache/appdata/app/db")), "A program that uses /mnt/user and a computer on the network have this folder open.\nWhat to do: Stop them, then try again."),
  "what has it open can't be found" => array($open, array(array(7, "bash")), "Not destroyed.\n- zfs unmount: cannot unmount '/mnt/cache/appdata/app/db': pool or dataset is busy\nWhat to do: Stop what uses it, or let it finish, then try again."),
  "a dataset can't be mounted again" => array(array("$app/db" => array("canmount" => "off")), array(array(8, "java", "", "a")), "filezilla has this folder open.\n- Its files don't show until it is mounted again. zfs mount: cannot mount '$app/db': 'canmount' property is set to 'off'\nWhat to do: Stop it, then try again."),
  "a snapshot is on hold" => array(array("$app/db@monday" => array("userrefs" => 1)), array(), "Not destroyed: these snapshots are on hold.\n- $app/db@monday\nWhat to do: See who holds them with zfs holds, release them if nothing needs them, then try again."),
  "a snapshot is being sent" => array(array("$app/db@monday" => array("sent" => true), "$app/logs" => array()), array(), "Only partly destroyed.\n- zfs destroy -r: cannot destroy snapshot $app/db@monday: dataset is busy\n- Gone: $app@monday and $app/logs\nWhat to do: Stop what uses it, or let it finish, then try again."),
  "a dataset in it was cloned from its snapshot" => array(array("$app@monday" => array("clones" => "$app/db")), array(), null),
  "datasets elsewhere were" => array(array("$app@monday" => array("clones" => "cache/copy,$app/db"), "$app/db@monday" => array("clones" => "cache/other")), array(),
    "Not destroyed: these were cloned from its snapshots and still need it.\n- cache/copy\n- cache/other\nWhat to do: For each one, run zfs promote and its name to keep it, or destroy it yourself, then try again."),
  "a volume is in it" => array(array("$app/vm" => array("type" => "volume", "mountpoint" => "-", "mounted" => "-")), array(), $outside("$app/vm (a volume)")),
  "a dataset in it isn't mounted" => array(array("$app/db" => array("mounted" => "no")), array(), $outside("$app/db (not mounted)")),
  "a dataset in it is mounted elsewhere" => array(array("$app/db" => array("mountpoint" => "/mnt/cache/other")), array(), $outside("$app/db (mounted at /mnt/cache/other)")),
  "a dataset in it is still mounted where it was before a rename" => array(array("$app/db" => array("at" => "/mnt/cache/before")), array(), $outside("$app/db (mounted at /mnt/cache/before)")),
  "zfs can't list it" => array(array($app => array("unreadable" => true)), array(), $unread),
  "a line of zfs's list can't be read" => array(array("$app/db" => array("mountpoint" => "/mnt/cache/appdata/app/d\tb")), array(), $unread),
);
$destroy = function($folder) use ($A) {
  $reply = post(array("action" => "deleteAppdata", "folders" => array("$A/$folder"), "zfs" => "yes"), array());
  clearstatcache();
  return $reply;
};
wipe($A); symlink("/mnt/cache/appdata", $A);
foreach ( $cases as $what => list($differs, $processes, $says) ) {
  $pool($differs);
  foreach ( $processes as $each ) $process(...$each);
  $before = $pooled();
  $line = logged(function() use (&$reply, $destroy) { $reply = $destroy("app"); });
  $partly = strpos((string)$says, "Only partly") === 0;
  check("zfs: $what: the reply", $reply === ( $says === null ? "deleted" : "refused " . ( $partly ? 0 : 1 ) . " of 1:\n$A/app\n$says" ), $reply);
  check("zfs: $what: the log", strpos($line, $says === null ? "zfs destroy -r $app" : "refused/failed delete: $A/app ") !== false, $line);
  if ( $says === null ) check("zfs: $what: it is all gone, and only it", $pooled() === "cache/appdata/apple\tyes\n" && ! file_exists("$A/app") && is_file("$A/apple/data"), $pooled());
  elseif ( $partly ) check("zfs: $what: only what the reply names is gone", $pooled() === str_replace(array("$app@monday\t-\n", "$app/logs\tyes\n"), "", $before) && is_file("$A/app/db/data"), $pooled());
  elseif ( ! isset($differs["$app/db"]["canmount"]) ) check("zfs: $what: nothing is gone", $pooled() === $before && is_file("$A/app/data"), $pooled());
}
$pool(array());
$line = logged(function() use (&$reply, $destroy) { $reply = $destroy("apple"); });
check("zfs: one with nothing in it goes without -r", $reply === "deleted" && strpos($line, "zfs destroy cache/appdata/apple") !== false && strpos($pooled(), "apple") === false && is_file("$A/app/db/data"), $reply . $line);
$pool(array($app => array("under" => true)));
$reply = $destroy("app");
check("zfs: files that were under it stay, and the reply says so", $reply === "refused 0 of 1:\n$A/app\nThe dataset is deleted, but files that were hidden under it are still in the folder.\nWhat to do: Look inside, then delete the folder too if nothing needs them." && $pooled() === "cache/appdata/apple\tyes\n" && is_file("$A/app/under"), $reply . $pooled());
$pool(array($app => array("own" => true)));
put("/tmp/acng-bin/rmdir", "#!/bin/sh\necho \"rmdir: failed to remove '\$1': Read-only file system\"\nexit 1\n");
chmod("/tmp/acng-bin/rmdir", 0755);
$reply = $destroy("app");
unlink("/tmp/acng-bin/rmdir");
check("zfs: its empty folder can't be removed, and the reply doesn't speak of files", $reply === "refused 0 of 1:\n$A/app\nNot fully deleted.\n- rmdir: failed to remove '/mnt/cache/appdata/app': Read-only file system\nWhat to do: A file may be in use or read-only. Check the System Log, then try again." && $pooled() === "cache/appdata/apple\tyes\n" && is_dir("$A/app"), $reply . $pooled());
$pool(array($app => array("suspends" => true)));
$reply = $destroy("app");
$gone = "cannot open '%s': pool I/O is currently suspended\n";
check("zfs: the pool stops answering", $reply === "refused 1 of 1:\n$A/app\nNot destroyed.\n- zfs destroy -r: " . sprintf($gone, $app) . "- Its files don't show until it is mounted again. zfs mount: " . sprintf($gone, $app) . "- Its files don't show until it is mounted again. zfs mount: " . sprintf($gone, "$app/db") . "What to do: Solve what zfs says, then try again.", $reply);
$pool(array("cache/appdata/my app" => array(), "cache/appdata/my app/vm" => array("type" => "volume", "mountpoint" => "-", "mounted" => "-")));
$reply = $destroy("my app");
check("zfs: a command to type has the space in a name escaped", strpos($reply, "Check them with zfs list -t all -r cache/appdata/my\\ app, destroy") !== false, $reply);
$pool(array());
$before = $pooled();
file_put_contents("$proc/self/mountinfo", "60 36 0:60 / /mnt/cache/appdata/app/tmp rw - tmpfs none rw\n", FILE_APPEND);
$reply = $destroy("app");
$mounted = "Another disk, share or dataset is mounted in it.\n- %s\nWhat to do: Unmount that first, don't delete what's in it. Then try again.";
check("zfs: another filesystem in it is named, and nothing is gone", $reply === "refused 1 of 1:\n$A/app\n" . sprintf($mounted, "/mnt/cache/appdata/app/tmp") && $pooled() === $before, $reply . $pooled());
$pool(array());
file_put_contents("$proc/self/mountinfo", "60 36 0:60 /  rw - tmpfs none rw\n", FILE_APPEND);   // no mount point in it
$reply = $destroy("app");
check("zfs: a line of the mount table can't be read, and nothing is gone", $reply === "refused 1 of 1:\n$A/app\n$unread" && $pooled() === $before, $reply . $pooled());
$pool(array("usb" => array("mountpoint" => "/mnt/cache/appdata/usb"), "usb/x" => array("mountpoint" => "/mnt/cache/appdata/usb/x")));
$reply = $destroy("usb");
check("zfs: a whole pool isn't destroyed", strpos($reply, "refused 1 of 1:\n$A/usb\nNot destroyed: this is a whole ZFS pool.") === 0 && is_file("$A/usb/x/data"), $reply);
// The folder of a dataset that isn't mounted only looks empty: it is neither offered nor deleted, whether the appdata share is a link or not.
// A backup pool's unmounted copy says nothing about files here, nor about another pool's empty folder, except through /mnt/user when its own folder is there (left's, not old's)
@mkdir("/mnt/backup/appdata", 0755, true);
$pool(array($app => array("mounted" => "no"), "$app/db" => array("mounted" => "no"), "cache/appdata/my app" => array("mounted" => "no"), "backup/plain" => array("mountpoint" => "/mnt/cache/appdata/plain", "mounted" => "no"), "backup/appdata/apple" => array("mounted" => "no"), "backup/appdata/left" => array("mounted" => "no"), "backup/appdata/old" => array("mounted" => "no"), "cache/appdata/new" => array()));
rmdir("/mnt/backup/appdata/old");
put("$A/plain/data", "x");     // files that aren't in the dataset
unlink("$A/new/data");         // a dataset with nothing in it
$notMounted = "isn't mounted, so its files don't show here.\nWhat to do: Mount it with zfs mount";
foreach ( array("a link" => array("$A/left"), "a user share" => array()) as $share => $left ) {
  if ( $share !== "a link" ) { unlink($A); shell_exec("cp -r /mnt/cache/appdata $A"); }
  foreach ( array("left", "old") as $folder ) @mkdir("$A/$folder");
  $list = scan(array(), "yes");
  check("zfs: with appdata $share, the folder of an unmounted dataset isn't offered", $list === array_merge(array($noApps, $several, "$A/apple"), $left, array("$A/new", "$A/old", "$A/plain")), json_encode($list));
  $reply = $destroy("my app");
  check("zfs: with appdata $share, nor is it deleted", is_dir("$A/my app") && $reply === "refused 1 of 1:\n$A/my app\nThe ZFS dataset cache/appdata/my app $notMounted cache/appdata/my\\ app, then try again.", $reply);
  $reply = $destroy("left");
  check("zfs: with appdata $share, an empty folder with an unmounted copy on another pool", $reply === ( $left ? "deleted" : "refused 1 of 1:\n$A/left\nThe ZFS dataset backup/appdata/left $notMounted backup/appdata/left, then try again." ), $reply);
}
// What a dataset's row says about it
wipe("/mnt/backup");
put("$tpl/my-apple.xml", template("apple", cfg("Path", "/config", "$A/apple")));
$reply = post(array("action" => "getOrphanAppdata", "fsscan" => "yes"), array("web" => "/srv/web:/data"));
$badge = function($name) { return "<span class='acng-zfs' title='ZFS dataset cache/appdata/$name. Deleting it also deletes any snapshots of it.'>ZFS</span>"; };
foreach ( array("apple" => array("", "Any snapshots of it are deleted too.", true), "new" => array(" acng-look", "The plugin can&#039;t tell what this is. Any snapshots of it are deleted too.", true), "plain" => array(" acng-look", "The plugin can&#039;t tell what this is.", false)) as $name => list($look, $warning, $zfs) ) {
  $box = "class='appdata$look' value='" . rawurlencode("$A/") . "$name' data-warning='$warning'" . ( $zfs ? " data-zfs='1'" : "" ) . "><span class='acng-app'>$name" . ( $zfs ? $badge($name) : "" ) . "</span>";
  check("zfs: the row of $name says what a delete of it takes", strpos(str_replace("%2F", "/", $reply), str_replace("%2F", "/", $box)) !== false, $reply);
}
wipe($tpl);
// A share can show one folder from several places. When one of them is a dataset, or something is mounted in the folder, the refusal names them
$pool(array());
put("/mnt/tank/appdata/apple/data", "x");
$reply = $destroy("apple");
check("delete: a folder on two disks, on one of them a dataset", $reply === "refused 1 of 1:\n$A/apple\nIt is on more than one disk, and part of it is a ZFS dataset.\n- /mnt/cache/appdata/apple (a ZFS dataset)\n- /mnt/tank/appdata/apple\nWhat to do: Delete the ones you don't need yourself."
  && is_file("/mnt/tank/appdata/apple/data") && strpos($pooled(), "cache/appdata/apple\tyes") !== false, $reply);
file_put_contents("$proc/self/mountinfo", "61 36 0:61 / /mnt/tank/appdata/apple/nas rw - fuse.rclone nas: rw\n", FILE_APPEND);
$reply = $destroy("apple");
check("delete: with a network share mounted in one of the two, that comes first", $reply === "refused 1 of 1:\n$A/apple\n" . sprintf($mounted, "/mnt/tank/appdata/apple/nas"), $reply);
foreach ( array("/mnt/cache/appdata/plain", "/mnt/tank/appdata/plain/nas") as $at ) {
  $pool(array());
  foreach ( array("cache", "tank") as $disk ) put("/mnt/$disk/appdata/plain/data", "x");
  file_put_contents("$proc/self/mountinfo", "61 36 0:61 / $at rw - fuse.rclone nas: rw\n", FILE_APPEND);
  $reply = $destroy("plain");
  check("delete: a plain folder with a mount at $at", $reply === "refused 1 of 1:\n$A/plain\n" . sprintf($mounted, $at) && is_file("$A/plain/data"), $reply);
}
$pool(array());
put("$proc/self/mountinfo", "");
$reply = $destroy("plain");
check("delete: nothing goes while the mounts can't be read", $reply === "refused 1 of 1:\n$A/plain\nThe mount table can't be read, so a mount in it can't be ruled out.\nWhat to do: Try again." && is_file("$A/plain/data"), $reply);
foreach ( array("disk1", "disk11", "user") as $disk ) @mkdir("/tmp/acng-pool/mnt/$disk/appdata/x", 0755, true);
$copies = function($folder) { return appdataCleanupNgFolderCopies($folder, "/tmp/acng-pool/mnt"); };
check("only a folder of the user share is looked for on every disk", $copies("/mnt/user/appdata/x") === array("/tmp/acng-pool/mnt/disk1/appdata/x", "/tmp/acng-pool/mnt/disk11/appdata/x") && $copies("/mnt/disk1/appdata/x") === array());
// What this container can't write stands in for a read-only snapshot, looked for by the inode number of the second path
symlink("/proc", "/mnt/disk9");
$readOnly = array();
foreach ( array("/sys /sys", "/proc /proc/sys", "/mnt/user/sys /proc/sys", "/dev/shm /dev/shm", "/sys /tmp", "/sys/fs /sys/fs", "/nowhere /sys") as $case ) {
  list($folder, $like) = explode(" ", $case);
  $readOnly[$case] = appdataCleanupNgReadOnlySubvolume($folder, fileinode($like));
}
unlink("/mnt/disk9");
check("a read-only subvolume is found at a folder, in it, and on the disk of a user share", array_slice(array_values($readOnly), 0, 3) === array("/sys", "/proc/sys", "/mnt/disk9/sys"), json_encode($readOnly));
check("one that can be written, another folder, one on a read-only disk and a folder that is gone don't count", array_slice(array_values($readOnly), 3) === array("", "", "", ""), json_encode($readOnly));
// Through /mnt/user0 a disk's folder is part of the folder, a pool's isn't
dockerCfg("/mnt/user0/appdata");
wipe($A); wipe("/mnt/user0");
foreach ( array("backup", "disk1") as $disk ) @mkdir("/mnt/$disk/appdata", 0755, true);
$pool(array("disk1/appdata/left" => array("mounted" => "no"), "backup/appdata/old" => array("mounted" => "no")));
foreach ( array("left", "old") as $folder ) @mkdir("/mnt/user0/appdata/$folder", 0755, true);
$list = scan(array(), "yes");
check("zfs: with appdata at /mnt/user0, the folder of an unmounted dataset on a disk isn't offered, one with a copy on a pool is", $list === array($noApps, $several, "/mnt/user0/appdata/old", "/mnt/cache/appdata/app", "/mnt/cache/appdata/apple"), json_encode($list));
foreach ( array("left" => "refused 1 of 1:\n/mnt/user0/appdata/left\nThe ZFS dataset disk1/appdata/left $notMounted disk1/appdata/left, then try again.", "old" => "deleted") as $folder => $says ) {
  $reply = post(array("action" => "deleteAppdata", "folders" => array("/mnt/user0/appdata/$folder")), array());
  check("zfs: with appdata at /mnt/user0, a delete of $folder", $reply === $says, $reply);
}
$pool(array("disk1/appdata/left" => array(), "disk1/appdata/old" => array()));
foreach ( array("backup", "user0") as $place ) put("/mnt/$place/appdata/old/data", "x");
$reply = post(array("action" => "getOrphanAppdata", "fsscan" => "yes"), array());
check("zfs: with appdata at /mnt/user0, only the row of a folder that is a dataset and nothing else says ZFS", strpos($reply, "title='ZFS dataset disk1/appdata/left.") !== false && strpos($reply, "title='ZFS dataset disk1/appdata/old.") === false, $reply);
foreach ( array("left" => "deleted", "old" => "refused 1 of 1:\n/mnt/user0/appdata/old\nIt is on more than one disk, and part of it is a ZFS dataset.\n- /mnt/backup/appdata/old\n- /mnt/disk1/appdata/old (a ZFS dataset)\nWhat to do: Delete the ones you don't need yourself.") as $folder => $says ) {
  $reply = post(array("action" => "deleteAppdata", "zfs" => "yes", "folders" => array("/mnt/user0/appdata/$folder")), array());
  check("zfs: with appdata at /mnt/user0, a delete of the dataset $folder", $reply === $says && ( strpos($pooled(), "disk1/appdata/$folder\t") === false ) === ( $says === "deleted" ), $reply . $pooled());
}

if ( $fail ) exit(1);
echo "stale template, folder size, scan list, delete, tree, preview and ZFS tests passed\n";
