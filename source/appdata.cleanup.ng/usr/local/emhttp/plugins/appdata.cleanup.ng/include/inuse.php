<?PHP
# What on this server uses which folders. What can't be read comes back as null, and then nothing may be offered or deleted.

# Docker's answer at $url, decoded; null when it gave no whole answer
function appdataCleanupNgDockerGet($url) {
  if ( ! method_exists("DockerClient","getDockerJSON") ) return null;
  $docker = new DockerClient();
  $whole = false;
  $ok = null;
  ob_start();   # without a socket the client prints its error
  $answer = @$docker->getDockerJSON($url,"GET",$ok,function($line) use (&$whole) { $whole = $whole || is_array(json_decode($line,true)); });
  ob_end_clean();
  # $ok is true or an error STRING; an answer that was cut short comes back as an empty list, the same as "none"
  return ( $ok === true && $whole ) ? $answer : null;
}

# the installed containers, name => host paths mounted into it; null, with $why for the user, when Docker can't say.
# From Docker's own list: Unraid's leaves out what a container got through --mount
function appdataCleanupNgContainers(&$why = null) {
  $running = is_dir("/var/lib/docker/tmp");
  $why = appdataCleanupNgDockerRefusal($running);
  $list = $running ? appdataCleanupNgDockerGet("/containers/json?all=1") : null;
  if ( $list === null ) return null;
  $containers = array();
  foreach ( $list as $container ) {
    if ( ! is_array($container['Mounts'] ?? null) ) return null;
    $names = preg_grep('#^/[^/]+$#',(array)($container['Names'] ?? array()));   # --link adds a second name, such as /web/db
    $name = $names ? substr(reset($names),1) : (string)($container['Id'] ?? "");
    $containers[$name] = appdataCleanupNgAbsolutePaths(array_column($container['Mounts'],"Source"));
  }
  return $containers;
}

# the VMs, name => host paths in its settings; null when the VM service is on but they can't be read
function appdataCleanupNgVms($serviceOn) {
  $dir = "/etc/libvirt/qemu";   # on libvirt.img, which is only mounted while the VM service runs
  $files = @scandir($dir);
  if ( $files === false ) return $serviceOn ? null : array();
  $vms = array();
  foreach ( preg_grep('/\.xml$/',$files) as $file ) {
    $xml = @file_get_contents($dir."/".$file);
    if ( $xml === false ) return null;
    $paths = array();
    preg_match_all('#/mnt/[^\'"<>\n]*#',$xml,$values);   # inside a value libvirt writes these as entities
    foreach ( $values[0] as $value ) {
      $value = html_entity_decode($value,ENT_QUOTES|ENT_XML1);
      preg_match_all('#/mnt/[^,]*#',$value,$options);   # a qemu argument lists its options with commas; a file name may hold one
      $paths = array_merge($paths,array($value),$options[0]);
    }
    $vms[substr($file,0,-4)] = appdataCleanupNgAbsolutePaths($paths);
  }
  return $vms;
}

# everything that uses folders, each as [name on the page, host paths, what a refusal says, what to do first];
# null, with $why for the user, when some of it can't be read
function appdataCleanupNgFolderUsers($containers,&$why = null) {
  $why = appdataCleanupNgDockerRefusal(true);
  $volumes = appdataCleanupNgDockerGet("/volumes");
  if ( $volumes === null || ! array_key_exists("Volumes",$volumes) ) return null;
  $docker = @my_parse_ini_file("/boot/config/docker.cfg");
  $service = @my_parse_ini_file("/boot/config/domain.cfg");
  $vms = appdataCleanupNgVms(($service['SERVICE'] ?? "") === "enable");
  $why = appdataCleanupNgExplain("","The VM service is on but its VMs can't be read, so the plugin can't tell which folders they use","Check Settings, VM Manager, then try again");
  if ( $vms === null ) return null;
  $users = array();
  foreach ( $containers as $name => $paths ) $users[] = array($name,$paths,"Mapped into an installed container","Remove the container, or change its mapping, first");
  foreach ( (array)$volumes['Volumes'] as $volume ) {
    # its folder is where a volume plugin mounts it, or in an option: a bind's "device", or the list in an overlay's "o"
    $options = (array)($volume['Options'] ?? array());
    $paths = array_merge(array($volume['Mountpoint'] ?? ""),array_values($options),preg_split('/[,:=]/',(string)($options['o'] ?? "")));
    $name = $volume['Name'] ?? "";
    $users[] = array($name." (Docker volume)",appdataCleanupNgAbsolutePaths($paths),"Used by the Docker volume ".$name,"If nothing needs it any more, run docker volume rm ".$name.", then try again");
  }
  foreach ( $vms as $name => $paths ) $users[] = array($name." (VM)",$paths,"Used by the VM ".$name,"Change the VM so it doesn't use this folder, or remove the VM, then try again");
  $users[] = array("Docker",appdataCleanupNgAbsolutePaths(array($docker['DOCKER_IMAGE_FILE'] ?? "")),"Docker keeps its own storage in it","Change where Docker keeps it in Settings, Docker, first");
  $places = array($service['IMAGE_FILE'] ?? "",$service['DOMAINDIR'] ?? "",$service['MEDIADIR'] ?? "");
  $users[] = array("VM service",appdataCleanupNgAbsolutePaths($places),"The VM service keeps its own storage in it","Change where it keeps it in Settings, VM Manager, first");
  return $users;
}

# the folders in use, canonical path => its user. A path that holds a whole appdata root (a backup tool's mount of /mnt/user)
# says nothing about one folder, so it is left out
function appdataCleanupNgInUse($users) {
  $roots = array();
  foreach ( appdataCleanupNgAppdataRoots() as $root ) $roots = array_merge($roots,appdataCleanupNgPathViews($root));
  $inUse = array();
  foreach ( $users as $user ) {
    foreach ( $user[1] as $path ) foreach ( appdataCleanupNgPathViews($path) as $view ) {
      $whole = array_filter($roots,function($root) use ($view) { return appdataCleanupNgPathUnder($root,$view); });
      if ( ! $whole ) $inUse += array($view => $user);
    }
  }
  return $inUse;
}

# the user of a folder, by any of its $names: it uses something in the folder, or something the folder is in; null when there is none
function appdataCleanupNgUsedBy($names,$inUse) {
  foreach ( $inUse as $path => $user ) foreach ( $names as $name ) {
    if ( appdataCleanupNgPathUnder($path,$name) || appdataCleanupNgPathUnder($name,$path) ) return $user;
  }
  return null;
}
