<?php
// Stale templates, folder sizes, the scan's list, what a delete refuses, the folder tree and a file's preview. It writes the paths below, so run it only in a throwaway container:
// docker run ... -e ACNG_TEST_CA_HELPERS=<CA's include/helpers.php> php:8.2-cli php .github/scripts/stale-and-size.test.php
require __DIR__ . "/throwaway-container.php";
acngTestRefuseUnlessThrowaway(array("/boot/config", "/dev/log", "/etc/libvirt", "/mnt/user", "/mnt/user0", "/mnt/disks", "/mnt/tank", "/var/lib/appdata.cleanup.ng", "/var/lib/docker", "/var/log/plugins", "/usr/local/emhttp", "/tmp/acng-bin", "/tmp/acng-slow", "/tmp/victim.json"));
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
function wipe($dir) { if ( is_dir($dir) || is_link($dir) ) exec("rm -rf " . escapeshellarg($dir)); }
function paths(...$configs) { return implode("", $configs); }
function cfg($type, $target, $value) { return "  <Config Name=\"x\" Target=\"$target\" Default=\"\" Mode=\"rw\" Description=\"\" Type=\"$type\" Display=\"always\" Required=\"false\" Mask=\"false\">$value</Config>\n"; }
function template($name, $configs) { return "<?xml version=\"1.0\"?>\n<Container version=\"2\">\n" . ( $name === null ? "" : "  <Name>$name</Name>\n" ) . "  <Repository>x/y</Repository>\n$configs</Container>\n"; }

$tpl = "/boot/config/plugins/dockerMan/templates-user";
$A = "/mnt/user/appdata";
// no datasets and no compose CLI: the real commands are never asked
foreach ( array("zfs" => 0, "docker" => 1, "docker-compose" => 1) as $command => $exit ) {
  put("/tmp/acng-bin/$command", "#!/bin/sh\nexit $exit\n");
  chmod("/tmp/acng-bin/$command", 0755);
}
putenv("PATH=/tmp/acng-bin:" . getenv("PATH"));

// Stale templates: one per template whose container isn't installed, with the appdata folder it would use
wipe($tpl);
put("$tpl/my-Plex.xml", template("Plex", cfg("Path", "/config", "$A/plex")));
put("$tpl/my-solo.xml", template("solo", cfg("Path", "/config", "$A/solo")));
put("$tpl/my-multi.xml", template("multi", paths(cfg("Variable", "TZ", "UTC"), cfg("Path", "/data", "/mnt/user/media"), cfg("Path", "/cache", "$A/multi-cache"), cfg("Path", "/config", "$A/multi"))));
put("$tpl/my-fallback.xml", template("fallback", paths(cfg("Path", "/data", "$A/first/data"), cfg("Path", "/other", "$A/second"))));
put("$tpl/my-nopath.xml", template("nopath", paths(cfg("Variable", "TZ", "UTC"), cfg("Variable", "APPDIR", "$A/varonly"))));
put("$tpl/my-noconfig.xml", template("noconfig", ""));
put("$tpl/my-noname.xml", template(null, cfg("Path", "/config", "$A/noname")));
put("$tpl/my-broken.xml", "<Container><Name>broken</Name>");
$stale = array();
foreach ( appdataCleanupNgStaleTemplates(array(" plex ")) as $t ) $stale[$t['name']] = array($t['seg'], $t['appdata'], basename($t['file']));
$expected = array(
  "fallback" => array("first", "$A/first/data", "my-fallback.xml"),
  "multi" => array("multi", "$A/multi", "my-multi.xml"),
  "noconfig" => array("", "", "my-noconfig.xml"),
  "nopath" => array("", "", "my-nopath.xml"),
  "solo" => array("solo", "$A/solo", "my-solo.xml"),
);
ksort($stale);
check("stale templates: installed, nameless and broken ones left out; a /config path wins, else the first appdata path", $stale === $expected, json_encode($stale));
$none = appdataCleanupNgStaleList(array_merge(array("plex"), array_keys($expected)));
check("stale templates: with every other one installed, the page doesn't claim it for the nameless and broken ones", strip_tags($none) === "Stale templates: none found.", $none);
check("stale templates: a single <Config> arrives as a record", isset(readXmlFile("$tpl/my-solo.xml")['Config']['@attributes']));

// Folder sizes: du's figure, cached by mtime in a private file that a planted link can't redirect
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
check("size: cached in a private file", is_file($cache) && (fileperms($cache) & 0777) === 0600 && json_decode(file_get_contents($cache), true) === array("$A/sized" => array($mtime, $du)), @file_get_contents($cache));
file_put_contents($cache, json_encode(array("$A/sized" => array($mtime, 123))));
check("size: the cached figure is used while the mtime matches", appdataCleanupNgFolderSizeBytes("$A/sized") === 123);
touch("$A/sized", $mtime + 60);
check("size: a changed mtime measures again", appdataCleanupNgFolderSizeBytes("$A/sized") === $du);
check("size: and caches the new figure", json_decode(file_get_contents($cache), true)["$A/sized"] === array($mtime + 60, $du), file_get_contents($cache));
symlink("$A/sized", "$A/sizedlink");
appdataCleanupNgFolderSizeBytes("$A/sizedlink");
check("size: keyed by the real path", array_keys(json_decode(file_get_contents($cache), true)) === array("$A/sized"), file_get_contents($cache));
unlink($cache);
file_put_contents("/tmp/victim.json", json_encode(array("$A/sized" => array($mtime + 60, 999))));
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
$reach = function($who) { return "\u{26A0} $who can reach appdata folders through a whole-share mount. Check that none of these folders is theirs."; };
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
$unsaved = array("\u{26A0} No saved template \u{2014} found by filesystem scan. Verify carefully before deleting.", "$A/nosaved");
check("scan: still once with the filesystem scan on", $list === array_merge(array($reach("FileZilla")), $rows, $unsaved), json_encode($list));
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
$delete = array("action" => "deleteAppdata", "paths" => array("$A/old"));
$reply = post($delete, $array);
check("delete: a folder a container maps through /mnt/user0 is refused", is_file("$A/old/live.db") && strpos($reply, "Mapped into an installed container") !== false, $reply);
$reply = post($delete, $media);
clearstatcache();
check("delete: a folder goes once no container maps it", ! file_exists("$A/old") && $reply === "deleted", $reply);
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
foreach ( array("/mnt/disks/ssd/appdata" => array($reach("krusader")), "/mnt/disks/appdata" => array($reach("krusader, web <b> (Compose stack)"), "$A/media/deep")) as $disk => $expected ) {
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
  foreach ( array("container" => "Mapped into an installed container", "stack" => "Used by a Compose stack") as $by => $reason ) {
    put("$old/live.db", "x");
    $compose($by === "stack" ? "$view/old:/config" : "/srv/web:/data");
    $binds = array("backup" => "$view/media:/media:ro") + ( $by === "container" ? array("app" => "$view/old:/config") : array() );
    $list = scan($binds);
    check("scan: with appdata at /mnt/user0, a folder a $by uses through $view is not offered, nor one inside a container's folder there", $list === array("/mnt/user0/appdata/left"), json_encode($list));
    $reply = post(array("action" => "deleteAppdata", "paths" => array($old)), $binds);
    check("delete: with appdata at /mnt/user0, a folder a $by uses through $view is refused", is_file("$old/live.db") && strpos($reply, $reason) !== false, $reply);
  }
}

// What else uses folders in appdata: a Docker volume (also one no container has), a VM, Docker's and the VM service's own storage
wipe($tpl); wipe($A); wipe("/mnt/user0");
unlink("/var/log/plugins/compose.manager.plg");
$vms = "/etc/libvirt/qemu";
$users = array(   // folder => what a delete of it says
  "media/deep" => "Mapped into an installed container", "vol dev" => "Used by the Docker volume app_config", "plugged" => "Used by the Docker volume by_plugin", "upper" => "Used by the Docker volume layers", "low, x=1" => "Used by the Docker volume layers",
  "Ann's VM, v2" => "Used by the VM Home Assistant", "shared" => "Used by the VM Home Assistant", "second" => "Used by the VM Home Assistant", "a, b" => "Used by the VM Home Assistant",
  "docker" => "Docker keeps its own storage in it", "libvirt" => "The VM service keeps its own storage in it", "domains" => "The VM service keeps its own storage in it", "isos" => "The VM service keeps its own storage in it", "drivers" => "The VM service keeps its own storage in it",
);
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
$syslog = stream_socket_server("udg:///dev/log", $errno, $error, STREAM_SERVER_BIND);
$list = scan($media, "yes");
stream_set_blocking($syslog, false);
$line = (string)stream_socket_recvfrom($syslog, 65535);
fclose($syslog); unlink("/dev/log");
check("scan: nor does the filesystem scan offer one of them", $list === array($reach("Home Assistant (VM)"), $unsaved[0], "$A/left"), json_encode($list));
check("scan: the log names what else than containers uses folders in appdata", strpos($line, "also_in_use_by=app_config (Docker volume) + by_plugin (Docker volume) + layers (Docker volume) + Home Assistant (VM) + Docker + VM service, offered=0, fs_offered=1") !== false, $line);
foreach ( $users as $folder => $reason ) {
  $reply = post(array("action" => "deleteAppdata", "paths" => array("$A/$folder")), $media);
  check("delete: $folder is refused, saying what uses it", is_file("$A/$folder/live.db") && strpos($reply, $reason) !== false, $reply);
}
// Something that decides "in use" can't be read: nothing is offered and nothing is deleted. Stale templates need only the containers
$scanAll = array("action" => "getOrphanAppdata", "fsscan" => "yes", "stale" => "yes");
$refuses = function($what, $page, $answer, $templates = true) use ($A, $scanAll) {
  $reply = post($scanAll, array());
  check("$what: the page offers no folder and says why", strpos($reply, $page) !== false && strpos($reply, "class='appdata'") === false && strpos($reply, "socket") === false, $reply);
  check("$what: stale templates are " . ( $templates ? "" : "not " ) . "listed", ( strpos($reply, "my-db.xml") !== false ) === $templates, $reply);
  $reply = post(array("action" => "deleteAppdata", "paths" => array("$A/left")), array());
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
check("scan: with the VM service off, its own folders are still in use, while its VMs can't be known", $list === array($unsaved[0], "$A/Ann's VM, v2", "$A/a, b", "$A/left", "$A/low, x=1", "$A/plugged", "$A/second", "$A/shared", "$A/upper", "$A/vol dev"), json_encode($list));
$docker = array("/containers/json?all=1" => '[{"Names":["/web/db","/db"],"Mounts":[]}]', "/volumes" => '{"Volumes":null,"Warnings":null}');   // --link gives db a second name
$reply = post($scanAll, array());
check("stale templates: an installed container is known by its own name", strpos($reply, "Stale templates: none") !== false, $reply);
check("scan: with no volumes at all, folders are offered", strpos($reply, "value='$A/left'") !== false, $reply);
$reply = post(array("action" => "getOrphanAppdata"), array());
check("stale templates: listed only when asked for", strpos($reply, "acng-templates") === false, $reply);
$docker = array();
wipe($tpl); wipe($A); wipe("/etc/libvirt"); unlink("/boot/config/domain.cfg");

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
// So does a row's folder, from the row's own browse link: one named that way, and one a template names on the cache pool
put("$A/caf\xE9 50% 'off'/in a row.txt", "x");
put("$A/pooled/on the cache pool.txt", "x");
put("$tpl/my-pooled.xml", template("pooled", cfg("Path", "/config", "/mnt/cache/appdata/pooled")));
$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?>' . post($scanAll, array()));
$opened = "";
foreach ( (new DOMXPath($dom))->query("//a[@class='acng-browse']/@data-path") as $link ) $opened .= post(array("root" => $link->value, "dir" => $link->value), array(), "tree.php");
foreach ( array("in a row.txt", "on the cache pool.txt") as $file ) check("browse: a row's link opens its folder ($file)", strpos($opened, ">$file</a>") !== false, $opened);
wipe($tpl); wipe("$A/caf\xE9 50% 'off'"); wipe("$A/pooled");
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
$reply = post(array("action" => "deleteAppdata", "paths" => array("$A/tree")), $media);
clearstatcache();
check("delete: a folder goes with its links, not what they point to", $reply === "deleted" && ! file_exists("$A/tree") && @file_get_contents("/mnt/user/other/<i>/film.mkv") === "x" && is_dir("$A/treehouse"), $reply);

if ( $fail ) exit(1);
echo "stale template, folder size, scan list, delete, tree and preview tests passed\n";
