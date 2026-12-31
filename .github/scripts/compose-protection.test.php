<?php
// Compose protection and the ignore list through the real helpers, on the real paths they read.
// It writes /boot/config and /mnt/user/appdata, so it runs only in a throwaway container: docker run ... php:8.2-cli
require __DIR__ . "/throwaway-container.php";
acngTestRefuseUnlessThrowaway(array("/boot/config", "/mnt/user", "/mnt/cache", "/mnt/disk1", "/tmp/acng-cwd", "/var/log/plugins"));
$helpers = $argv[1] ?? __DIR__ . "/../../source/appdata.cleanup.ng/usr/local/emhttp/plugins/appdata.cleanup.ng/include/helpers.php";
require $helpers;
require dirname($helpers) . "/inuse.php";
@mkdir("/var/log/plugins", 0755, true);
touch("/var/log/plugins/compose.manager.plg");   // Compose Manager installed

$fail = 0;
function check($name, $ok, $detail = "") {
  global $fail;
  if ( ! $ok ) { $fail++; echo "FAIL: $name $detail\n"; }
}
function put($path, $body) { @mkdir(dirname($path), 0755, true); file_put_contents($path, $body); }
function wipe($dir) { if ( is_dir($dir) ) exec("rm -rf " . escapeshellarg($dir)); }

$projects = "/boot/config/plugins/compose.manager/projects";
$appdata = "/mnt/user/appdata";
$bind = function($folder) { return "services:\n  app:\n    image: x\n    volumes:\n      - /mnt/user/appdata/$folder:/config\n"; };

// name => [files to create (path => body), folders that must be protected, expect uncertain]
$cases = array(
  "a plain stack" => array(array("$projects/p/docker-compose.yml" => $bind("plain")), array("plain"), false),
  "a stack folder inside appdata" => array(array(
    "$projects/p/indirect" => "$appdata/home",
    "$appdata/home/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - data:/data\nvolumes:\n  data: {}\n",
  ), array("home"), false),
  "indirect naming a compose file" => array(array(
    "$projects/p/indirect" => "$appdata/filemode/prod.yml", "$projects/p/indirect_mode" => "file",
    "$appdata/filemode/prod.yml" => $bind("fileapp"),
  ), array("fileapp", "filemode"), false),
  "indirect naming a file, no mode" => array(array(
    "$projects/p/indirect" => "$appdata/filemode/prod.yml", "$appdata/filemode/prod.yml" => $bind("fileapp"),
  ), array("fileapp"), false),
  "a relative bind" => array(array(
    "$projects/p/indirect" => $appdata, "$appdata/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - ./relapp:/config\n    env_file:\n      - .env\n",
  ), array("relapp"), false),
  "extra_compose_files" => array(array(
    "$projects/p/docker-compose.yml" => "services: {}\n", "$projects/p/extra_compose_files" => "# more\nextra.yml\n",
    "$projects/p/extra.yml" => $bind("extra"),
  ), array("extra"), false),
  "COMPOSE_FILE in .env" => array(array(
    "$projects/p/docker-compose.yml" => "services: {}\n", "$projects/p/.env" => "COMPOSE_FILE=docker-compose.yml:more.yml\n",
    "$projects/p/more.yml" => $bind("envapp"),
  ), array("envapp"), false),
  "a variable from envpath" => array(array(
    "$projects/p/envpath" => "/mnt/user/settings/stack.env", "/mnt/user/settings/stack.env" => "APPDIR=/mnt/user/appdata/envvar\n",
    "$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - \${APPDIR}:/config\n",
  ), array("envvar"), false),
  "a bind on another pool" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - /mnt/nvme/appdata/poolapp:/config\n"), array("poolapp"), false),
  "a bind on an array disk" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - /mnt/disk1/appdata/diskapp:/config\n"), array("diskapp"), false),
  "a long-syntax bind led by source" => array(array(
    "$projects/p/indirect" => $appdata, "$appdata/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - source: ./longapp\n        target: /config\n        type: bind\n",
  ), array("longapp"), false),
  "the env file's folder" => array(array(
    "$projects/p/envpath" => "$appdata/secrets/stack.env", "$appdata/secrets/stack.env" => "TZ=UTC\n", "$projects/p/docker-compose.yml" => "services: {}\n",
  ), array("secrets"), false),
  "an extra compose file's folder" => array(array(
    "$projects/p/docker-compose.yml" => "services: {}\n", "$projects/p/extra_compose_files" => "$appdata/shared/extra.yml\n", "$appdata/shared/extra.yml" => "services: {}\n",
  ), array("shared"), false),
  "an env_file above the folder" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    env_file:\n      - ../shared.env\n    volumes:\n      - /mnt/user/appdata/envf:/config\n"), array("envf"), false),
  "a commented pool bind" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - type: bind\n        source: /mnt/nvme/appdata/poolc   # main data\n        target: /config\n"), array("poolc"), false),
  "a commented relative bind" => array(array(
    "$projects/p/indirect" => $appdata, "$appdata/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - type: bind\n        source: ./relc   # config\n        target: /config\n",
  ), array("relc"), false),
  "a bind through /mnt/user0" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - /mnt/user0/appdata/arrapp:/config\n"), array("arrapp"), false),
  "a one-line volume list" => array(array(
    "$projects/p/indirect" => $appdata, "$appdata/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes: [\"./flowapp:/config\", \"./second:/x\"]\n",
  ), array("flowapp", "second"), false),
  "an apostrophe in a quoted path" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - \"/mnt/nvme/appdata/Bob's app:/config\"\n"), array("Bob's app"), false),
  "a quoted path with a hash" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - \"/mnt/nvme/appdata/Plex #2:/config\"   # second server\n"), array("Plex #2"), false),
  "Windows line endings" => array(array(
    "$projects/p/indirect" => $appdata, "$appdata/docker-compose.yml" => "services:\r\n  app:\r\n    image: x\r\n    volumes:\r\n      - type: bind\r\n        source: ./crlf\r\n        target: /config\r\n      - /mnt/nvme/appdata/crlf2:/x\r\n",
  ), array("crlf", "crlf2"), false),
  "a one-line list bind on another pool" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes: [\"/mnt/nvme/appdata/flowabs:/config\", /mnt/nvme/appdata/flowabs2:/y]\n"), array("flowabs", "flowabs2"), false),
  "a one-line map bind on another pool" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - {type: bind, source: /mnt/nvme/appdata/flowmap, target: /x}\n"), array("flowmap"), false),
  "a named volume's device on another pool" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - devdata:/config\nvolumes:\n  devdata:\n    driver_opts:\n      type: none\n      o: bind\n      device: /mnt/nvme/appdata/devbind\n"), array("devbind"), false),
  "a device in a one-line map" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\nvolumes:\n  devdata:\n    driver_opts: {type: none, o: bind, device: /mnt/nvme/appdata/devflow}\n"), array("devflow"), false),
  "an unset variable in a device" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\nvolumes:\n  devdata:\n    driver_opts:\n      o: bind\n      device: \${NOPE}/x\n"), array(), true),
  "a secret file on another pool" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\nsecrets:\n  db:\n    file: /mnt/nvme/appdata/secretapp/db.txt\n"), array("secretapp"), false),
  "a quoted source key" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - \"type\": bind\n        \"source\": \"/mnt/nvme/appdata/quotedkey\"\n"), array("quotedkey"), false),
  "a relative source in a one-line map" => array(array(
    "$projects/p/indirect" => $appdata, "$appdata/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - {type: bind, source: ./flowrel , target: /x}\n",
  ), array("flowrel"), false),
  "a ../ source in a one-line map" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - {type: bind, source: ../appdata/x, target: /x}\n"), array(), true),
  "an unset variable with :? in a short bind" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - \${NOPE:?set it}/x:/config\n"), array(), true),
  "a :? variable that is set" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - \${SETV:?missing}/qset:/config\n", "$projects/p/.env" => "SETV=/mnt/user/appdata\n"), array("qset"), false),
  "a :+ alternative" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - \${SETV:+/mnt/nvme/appdata/plusalt}:/config\n", "$projects/p/.env" => "SETV=1\n"), array("plusalt"), false),
  "an unset variable in a one-line list" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes: [\"\${NOPE}/flowvar:/config\"]\n"), array(), true),
  "an unset variable in a one-line map" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - {type: bind, source: \${NOPE}/x, target: /x}\n"), array(), true),
  "an unset variable led by - source" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - source: \${APPDIR}\n        target: /config\n        type: bind\n"), array(), true),
  "a variable only another .env sets" => array(array(
    "$projects/p/envpath" => "/mnt/user/settings/stack.env", "/mnt/user/settings/stack.env" => "OTHER=1\n", "$projects/p/.env" => "APPDIR=/mnt/user/appdata/notused\n",
    "$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - \${APPDIR:-/mnt/user/appdata/realdef}:/config\n",
  ), array("realdef", "notused"), false),
  "a variable set twice in the env file" => array(array(
    "$projects/p/.env" => "APPDIR=/mnt/user/appdata/firstset\nAPPDIR=/mnt/user/appdata/lastset\n",
    "$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - \${APPDIR}:/config\n",
  ), array("lastset"), false),
  "an inline comment in the env file" => array(array(
    "$projects/p/.env" => "APPDIR=/mnt/user/appdata # root\n",
    "$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - \${APPDIR}/inlinecmt:/config\n",
  ), array("inlinecmt"), false),
  "a quoted env value, then a comment" => array(array(
    "$projects/p/.env" => "APPDIR=\"/mnt/user/appdata\" # root\n",
    "$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - \${APPDIR}/quotedcmt:/config\n",
  ), array("quotedcmt"), false),
  "a missing compose file" => array(array("$projects/p/indirect" => "$appdata/gone/prod.yml", "$projects/p/indirect_mode" => "file"), array(), true),
  "a missing compose folder" => array(array("$projects/p/indirect" => "$appdata/gone"), array(), true),
  "file mode naming a folder" => array(array("$projects/p/indirect" => "$appdata/home", "$projects/p/indirect_mode" => "file", "$appdata/home/docker-compose.yml" => "services: {}\n"), array(), true),
  "an unknown mode" => array(array("$projects/p/indirect" => "$appdata/home", "$projects/p/indirect_mode" => "weird", "$appdata/home/docker-compose.yml" => "services: {}\n"), array(), true),
  "a broken target kept for repair" => array(array("$projects/p/indirect.invalid" => "$appdata/old", "$projects/p/docker-compose.yml" => "services: {}\n"), array(), true),
  "a ../ bind" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    image: x\n    volumes:\n      - ../elsewhere:/config\n"), array(), true),
  "include" => array(array("$projects/p/docker-compose.yml" => "include:\n  - other.yml\nservices: {}\n"), array(), true),
  "extends" => array(array("$projects/p/docker-compose.yml" => "services:\n  app:\n    extends:\n      file: base.yml\n      service: app\n"), array(), true),
);
foreach ( $cases as $name => $case ) {
  list($files, $folders, $uncertainWanted) = $case;
  wipe("/boot/config/plugins/compose.manager"); wipe($appdata); wipe("/mnt/user/settings"); wipe("/mnt/user/stacks");
  @mkdir($projects . "/p", 0755, true);
  @mkdir($appdata . "/home", 0755, true);
  foreach ( $files as $path => $body ) put($path, $body);
  $uncertain = null;
  $protected = appdataCleanupNgComposeReferencedPaths($uncertain);
  foreach ( $protected as $path ) check("$name: protects a folder, not a file: $path", ! is_file($path));
  check("$name: uncertain", ($uncertain !== array()) === $uncertainWanted, json_encode(array("uncertain" => $uncertain, "protected" => $protected)));
  foreach ( $folders as $folder ) check("$name: protects $folder", in_array("$appdata/$folder", $protected, true), json_encode($protected));
}

// Env values as docker compose v5.7.0 reads them (each probed with "docker compose config")
foreach ( array(
  'V=/mnt/a # comment' => '/mnt/a', 'V=/mnt/b#nocomment' => '/mnt/b#nocomment', 'V="/mnt/c" # comment' => '/mnt/c',
  "V='/mnt/d' # comment" => '/mnt/d', 'V="/mnt/e # inside"' => '/mnt/e # inside', "V=/mnt/f\t# tab" => "/mnt/f\t# tab",
  'V=  /mnt/g  ' => '/mnt/g', 'V= # only a comment' => '# only a comment', 'V="/mnt/m"#nospace' => '/mnt/m',
  'V="/mnt/o\"q" # c' => '/mnt/o"q', 'V="/mnt/a\\\\b"' => '/mnt/a\\b', 'V="/mnt/a\$b"' => '/mnt/a$b', 'V="/mnt/a\qb"' => '/mnt/a\qb',
  "V='/mnt/a\\nb'" => '/mnt/a\nb', 'V = /mnt/s' => '/mnt/s',
) as $line => $want ) check("env value of $line", (appdataCleanupNgEnvLine($line)[1] ?? null) === $want, json_encode(appdataCleanupNgEnvLine($line)));

// A file the scan needs that is there but can't be read leaves the stack uncertain: a nobody process reads a root-only one
$defaulted = "services:\n  app:\n    image: x\n    volumes:\n      - \${APPDIR:-/mnt/user/appdata/envdef}:/config\n";
$unreadable = array(
  ".env" => array("$projects/p/docker-compose.yml" => $defaulted, "$projects/p/.env" => "APPDIR=/mnt/user/appdata/hidden\n"),
  "envpath" => array("$projects/p/docker-compose.yml" => $defaulted, "$projects/p/envpath" => "/mnt/user/settings/stack.env", "/mnt/user/settings/stack.env" => "APPDIR=/mnt/user/appdata/hidden\n"),
  "extra_compose_files" => array("$projects/p/docker-compose.yml" => "services: {}\n", "$projects/p/extra_compose_files" => "extra.yml\n", "$projects/p/extra.yml" => $bind("extra")),
  "indirect_mode" => array("$projects/p/indirect" => "$appdata/home", "$projects/p/indirect_mode" => "file", "$appdata/home/docker-compose.yml" => $bind("modeapp")),
  "docker-compose.yml" => array("$projects/p/docker-compose.yml" => $bind("own")),
);
foreach ( $unreadable as $name => $files ) {
  wipe("/boot/config/plugins/compose.manager"); wipe($appdata); wipe("/mnt/user/settings");
  foreach ( $files as $path => $body ) put($path, $body);
  chmod("$projects/p/$name", 0600);
  $child = proc_open(array(PHP_BINARY, "-r", "posix_setgid(65534); posix_setuid(65534); require " . var_export($helpers, true) . "; \$u = null; \$p = appdataCleanupNgComposeReferencedPaths(\$u); echo json_encode(array(\$u, \$p));"), array(1 => array("pipe", "w")), $pipes);
  $said = stream_get_contents($pipes[1]);
  proc_close($child);
  check("an unreadable $name: uncertain", ! empty(json_decode($said, true)[0] ?? null), $said);
  unlink("$projects/p/$name");
  symlink("/sys/kernel/uevent_seqnum", "$projects/p/$name");   // it gives less than its size says, as a file does after a read error
  $uncertain = null;
  appdataCleanupNgComposeReferencedPaths($uncertain);
  check("a read error in $name: uncertain", ! empty($uncertain));
  unlink("$projects/p/$name");   // with rm, PHP would still write through the link
}

// A compose source reached through a symlink protects the real folder, and its relative binds
wipe("/boot/config/plugins/compose.manager"); wipe($appdata); wipe("/mnt/user/stacks");
@mkdir("$projects/p", 0755, true);
put("$appdata/linked/docker-compose.yml", "services:\n  app:\n    image: x\n    volumes:\n      - ./config:/config\n");
@mkdir("/mnt/user/stacks", 0755, true);
symlink("$appdata/linked", "/mnt/user/stacks/linked");
put("$projects/p/indirect", "/mnt/user/stacks/linked");
$uncertain = null;
$protected = appdataCleanupNgComposeReferencedPaths($uncertain);
check("a symlinked compose source", $uncertain === array() && in_array("$appdata/linked", $protected, true), json_encode(array($uncertain, $protected)));

// A relative envpath is relative to the project folder, wherever PHP happens to run
wipe("/boot/config/plugins/compose.manager"); wipe("/tmp/acng-cwd");
put("/tmp/acng-cwd/stack.env", "APPDIR=/mnt/user/appdata/wrong\n");
put("$projects/p/stack.env", "APPDIR=/mnt/user/appdata/right\n");
put("$projects/p/envpath", "stack.env");
put("$projects/p/docker-compose.yml", "services:\n  app:\n    image: x\n    volumes:\n      - \${APPDIR}:/config\n");
$cwd = getcwd(); chdir("/tmp/acng-cwd");
$uncertain = null;
$protected = appdataCleanupNgComposeReferencedPaths($uncertain);
chdir($cwd);
check("a relative envpath", in_array("$appdata/right", $protected, true) && ! in_array("$appdata/wrong", $protected, true), json_encode($protected));

// A stacks folder moved in Compose Manager's settings into appdata, as its own example suggests
$cmCfg = "/boot/config/plugins/compose.manager/compose.manager.cfg";
wipe("/boot/config/plugins/compose.manager"); wipe($appdata);
put($cmCfg, "PROJECTS_FOLDER=\"$appdata/compose_projects/\"\n");
put("$appdata/compose_projects/s/docker-compose.yml", $bind("moved"));
put("$projects/p/docker-compose.yml", $bind("oldplace"));
$uncertain = null;
$protected = appdataCleanupNgComposeReferencedPaths($uncertain);
check("a moved stacks folder: its stacks are read", $uncertain === array() && in_array("$appdata/moved", $protected, true), json_encode(array($uncertain, $protected)));
check("a moved stacks folder: the default one is no longer read", ! in_array("$appdata/oldplace", $protected, true), json_encode($protected));
wipe("$appdata/compose_projects/s");
$protected = appdataCleanupNgComposeReferencedPaths($uncertain);
check("a moved stacks folder with no stacks yet: the folder itself is protected", in_array("$appdata/compose_projects", $protected, true), json_encode($protected));
put($cmCfg, "PROJECTS_FOLDER=\"/mnt/disks/gone/stacks\"\n");
$protected = appdataCleanupNgComposeReferencedPaths($uncertain);
check("a moved stacks folder that is missing: uncertain", $uncertain === array("Compose Manager: its stacks folder /mnt/disks/gone/stacks is missing or can't be read"), json_encode($uncertain));
put($cmCfg, "PROJECTS_FOLDER=\"stacks\"\n");
appdataCleanupNgComposeReferencedPaths($uncertain);
check("a relative stacks folder setting: uncertain", strpos($uncertain[0] ?? "", "isn't an absolute path") !== false, json_encode($uncertain));
check("a relative stacks folder setting: diagnostics say the folder is unknown", strpos(appdataCleanupNgBuildDiagnostics(), "stacks folder  : unknown (Compose Manager: its stacks folder setting stacks isn't an absolute path)") !== false);
put($cmCfg, "PROJECTS_FOLDER=\"/mnt/user/appdata/unclosed\n");
appdataCleanupNgComposeReferencedPaths($uncertain);
check("a settings file that doesn't parse: uncertain", strpos($uncertain[0] ?? "", "can't be read") !== false, json_encode($uncertain));
// glob would read the brackets as a pattern and find no stacks
put($cmCfg, "PROJECTS_FOLDER=\"$appdata/compose [1]\"\n");
put("$appdata/compose [1]/s/docker-compose.yml", $bind("bracketed"));
$protected = appdataCleanupNgComposeReferencedPaths($uncertain);
check("a stacks folder named with brackets: its stacks are read", $uncertain === array() && in_array("$appdata/bracketed", $protected, true), json_encode(array($uncertain, $protected)));
// a stacks folder that can be entered but not listed: a nobody process, a folder with no read permission
chmod("$appdata/compose [1]", 0711);
$child = proc_open(array(PHP_BINARY, "-r", "posix_setgid(65534); posix_setuid(65534); require " . var_export($helpers, true) . "; \$u = null; appdataCleanupNgComposeReferencedPaths(\$u); echo json_encode(\$u);"), array(1 => array("pipe", "w")), $pipes);
$said = stream_get_contents($pipes[1]);
proc_close($child);
check("a stacks folder that can't be listed: uncertain", strpos($said, "can't be listed") !== false, $said);
put($cmCfg, "PROJECTS_FOLDER=\"$appdata/compose_projects\"\n");
chmod($cmCfg, 0600);
$child = proc_open(array(PHP_BINARY, "-r", "posix_setgid(65534); posix_setuid(65534); require " . var_export($helpers, true) . "; \$u = null; appdataCleanupNgComposeReferencedPaths(\$u); echo json_encode(\$u);"), array(1 => array("pipe", "w")), $pipes);
$said = stream_get_contents($pipes[1]);
proc_close($child);
check("an unreadable Compose Manager settings file: uncertain", strpos($said, "can't be read, so where its stacks are") !== false, $said);
unlink($cmCfg);
symlink("/sys/kernel/uevent_seqnum", $cmCfg);
appdataCleanupNgComposeReferencedPaths($uncertain);
check("a read error in Compose Manager's settings file: uncertain", strpos($uncertain[0] ?? "", "can't be read, so where its stacks are") !== false, json_encode($uncertain));
unlink($cmCfg);
wipe("/boot/config/plugins/compose.manager"); wipe($appdata);

// Each stack that can't be read is named with why; with Compose Manager uninstalled, the stacks it left are ignored
wipe("/boot/config/plugins/compose.manager"); wipe($appdata);
put("$projects/gone/indirect", "/mnt/user/data/composetest");
put("$projects/p/docker-compose.yml", $bind("kept"));
$uncertain = null;
$protected = appdataCleanupNgComposeReferencedPaths($uncertain);
check("a missing compose location: named with why", $uncertain === array("gone: its compose location /mnt/user/data/composetest is missing or can't be read") && in_array("$appdata/kept", $protected, true), json_encode(array($uncertain, $protected)));
unlink("/var/log/plugins/compose.manager.plg");
$protected = appdataCleanupNgComposeReferencedPaths($uncertain);
touch("/var/log/plugins/compose.manager.plg");
check("Compose Manager uninstalled: the stacks it left are ignored", $uncertain === array() && $protected === array(), json_encode(array($uncertain, $protected)));

// The containers whose binds reach every appdata folder: appdata is on the cache pool, and disk1 holds none of it
foreach ( array($appdata, "/mnt/cache/appdata", "/mnt/disk1/films") as $folder ) @mkdir($folder, 0755, true);
$users = array("FileZilla" => array("/mnt/user"), "app" => array("/mnt/user/appdata/app"), "notifiarr" => array("/mnt/cache", "/mnt/user"), "noMounts" => array());
$mounters = appdataCleanupNgRootMounters(array_map(function($name, $paths) { return compact("name", "paths"); }, array_keys($users), $users));
check("whole-share mounts named once each", $mounters === array("FileZilla", "notifiarr"), json_encode($mounters));
$covers = array_map("appdataCleanupNgCoversAppdataRoot", array("/", "/mnt", "/mnt/user/", "/mnt/cache", "/mnt/user/appdata", "/mnt/disk1", "/mnt/user/appdata/media"));
check("a mount of the whole appdata root is told apart from one of a disk without appdata, or inside appdata", $covers === array(true, true, true, true, true, false, false), json_encode($covers));

// The ignore list
$ignore = appdataCleanupNgIgnoreFile();
wipe(dirname($ignore));
@mkdir($appdata, 0755, true);
check("ignore: add", appdataCleanupNgAddIgnore("$appdata/one") && appdataCleanupNgAddIgnore("$appdata/two"));
check("ignore: both kept", file($ignore, FILE_IGNORE_NEW_LINES) === array("$appdata/one", "$appdata/two"), file_get_contents($ignore));
check("ignore: remove", appdataCleanupNgRemoveIgnore("$appdata/one") && file($ignore, FILE_IGNORE_NEW_LINES) === array("$appdata/two"));
appdataCleanupNgIgnoreList();   // cache it, then change the file behind it
file_put_contents($ignore, "$appdata/two\n$appdata/outside-edit\n");
$before = fileinode($ignore);
appdataCleanupNgAddIgnore("$appdata/three");
check("ignore: a change reads the list fresh", file($ignore, FILE_IGNORE_NEW_LINES) === array("$appdata/two", "$appdata/outside-edit", "$appdata/three"), file_get_contents($ignore));
clearstatcache();
check("ignore: written whole, by rename", fileinode($ignore) !== $before && glob($ignore . ".tmp*") === array());
$lock = fopen(dirname($ignore) . "/ignore.lock", "c");
flock($lock, LOCK_EX);
$writer = proc_open(array(PHP_BINARY, "-r", "require " . var_export($helpers, true) . "; appdataCleanupNgAddIgnore('$appdata/four');"), array(), $pipes);
usleep(400000);
check("ignore: a second writer waits for the lock", strpos(file_get_contents($ignore), "four") === false);
flock($lock, LOCK_UN);
proc_close($writer);
check("ignore: and then writes", strpos(file_get_contents($ignore), "$appdata/four") !== false, file_get_contents($ignore));

// A list that is there but can't be read is never replaced: a nobody process changes a root-only list in a world-writable folder
file_put_contents($ignore, "$appdata/keepme\n");
chmod($ignore, 0600); chmod(dirname($ignore), 0777); chmod(dirname($ignore) . "/ignore.lock", 0666);
$child = proc_open(array(PHP_BINARY, "-r", "posix_setgid(65534); posix_setuid(65534); require " . var_export($helpers, true) . "; var_export(appdataCleanupNgAddIgnore('$appdata/new'));"), array(1 => array("pipe", "w")), $pipes);
$said = stream_get_contents($pipes[1]);
proc_close($child);
clearstatcache();
check("ignore: an unreadable list is left as it was", $said === "false" && file_get_contents($ignore) === "$appdata/keepme\n", $said . " " . json_encode(file_get_contents($ignore)));
chmod(dirname($ignore), 0755);

if ( $fail ) exit(1);
echo "compose protection and ignore list tests passed (" . count($cases) . " compose cases)\n";
