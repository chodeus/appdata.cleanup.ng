<?PHP
# What on this server uses which folders, and which the user wants left alone. What can't be read comes back as null: then nothing may be offered
# or deleted. While the VM service is off its VMs can't be known, which alone blocks nothing, unless it keeps them right in the appdata share

# why nothing is offered or deleted when Docker can't say which folders are in use
function appdataCleanupNgDockerRefusal($running) {
  return $running ? appdataCleanupNgExplain("","Docker didn't answer, so the plugin can't tell which folders are in use","Try again in a minute")
    : appdataCleanupNgExplain("","Docker isn't running, so the plugin can't tell which folders are in use","Start Docker in Settings, Docker, then try again");
}

# the same when a file on Unraid's boot device can't be read: $what it is, and what that leaves $unknown
function appdataCleanupNgSettingsRefusal($what,$unknown) {
  return appdataCleanupNgExplain("",$what." can't be read, so the plugin can't tell ".$unknown,"Check Unraid's boot device, usually the USB flash drive, then try again");
}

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

# the installed containers, name => the host side of each of its mounts; null, with $why for the user, when Docker can't say.
# From Docker's own list: Unraid's leaves out what a container got through --mount
function appdataCleanupNgContainers(&$why = null) {
  $running = is_dir("/var/lib/docker/tmp");
  $why = appdataCleanupNgDockerRefusal($running);
  $list = $running ? appdataCleanupNgDockerGet("/containers/json?all=1") : null;
  if ( $list === null ) return null;
  $containers = array();
  foreach ( $list as $container ) {
    if ( ( $container['State'] ?? "" ) === "dead" ) continue;   # what a failed removal left; Unraid 7.4.1's Docker tab hides it too
    if ( ! is_array($container['Mounts'] ?? null) ) return null;
    $names = preg_grep('#^/[^/]+$#',(array)($container['Names'] ?? array()));   # --link adds a second name, such as /web/db
    $name = $names ? substr(reset($names),1) : (string)($container['Id'] ?? "");
    $containers[$name] = array_column($container['Mounts'],"Source");
  }
  return $containers;
}

# the Docker volumes, name => host paths; null, with $why for the user, when Docker can't list them all
function appdataCleanupNgVolumes(&$why = null) {
  $why = appdataCleanupNgDockerRefusal(true);
  $answer = appdataCleanupNgDockerGet("/volumes");
  if ( $answer === null || ! array_key_exists("Volumes",$answer) ) return null;
  if ( ! empty($answer['Warnings']) ) {   # a volume plugin that fails: its volumes may not be in the list
    $why = appdataCleanupNgExplain("","Docker can't list every volume, so the plugin can't tell which folders are in use",
      "Start the volume plugin it names again, or remove it and restart Docker, then try again",$answer['Warnings']);
    return null;
  }
  $volumes = array();
  foreach ( (array)$answer['Volumes'] as $volume ) {
    # its folder is where a volume plugin mounts it, or in an option: a bind's "device", or the list in an overlay's "o" (\, and \: are part of a name)
    $options = (array)($volume['Options'] ?? array());
    preg_match_all('#/(?:[^,:\\\\]|\\\\.)*#',(string)($options['o'] ?? ""),$listed);
    $volumes[$volume['Name'] ?? ""] = array_merge(array($volume['Mountpoint'] ?? ""),array_values($options),preg_replace('/\\\\(.)/','$1',$listed[0]));
  }
  return $volumes;
}

# the VMs, name => host paths in its settings; null when they can't be read, or aren't there though they are $needed
function appdataCleanupNgVms($needed) {
  $dir = "/etc/libvirt/qemu";   # on libvirt.img, mounted while the VM service runs: without it not there, so an empty one means no VMs
  $files = @scandir($dir);
  if ( $files === false ) return ( $needed || is_dir($dir) ) ? null : array();
  $vms = array();
  foreach ( preg_grep('/\.xml$/',$files) as $file ) {
    $xml = appdataCleanupNgReadWhole($dir."/".$file);
    if ( $xml === false ) return null;
    $paths = array();
    preg_match_all('#/mnt/[^\'"<>\n]*#',$xml,$values);   # inside a value libvirt writes these as entities
    foreach ( $values[0] as $value ) {
      $value = html_entity_decode($value,ENT_QUOTES|ENT_XML1);
      preg_match_all('#/mnt/(?:[^,]|,,)*#',$value,$options);   # a qemu argument lists its options with commas, and doubles one in a name
      $paths = array_merge($paths,array($value),str_replace(",,",",",$options[0]));
    }
    $vms[substr($file,0,-4)] = $paths;
  }
  return $vms;
}

# true when the VM service is off but was set up, so there may be VMs whose folders can't be known
function appdataCleanupNgVmsUnknown() {
  $service = appdataCleanupNgReadSettings("/boot/config/domain.cfg");
  return ( $service['SERVICE'] ?? "" ) !== "enable" && is_file($service['IMAGE_FILE'] ?? "");
}

# the Compose Manager stacks, name on the page => host paths; null, with $why for the user, when they can't all be read
function appdataCleanupNgStacks(&$why = null) {
  $paths = appdataCleanupNgComposeReferencedPaths($unread,$rootBound);
  $why = $paths === null
    ? appdataCleanupNgExplain("","Compose Manager's stacks can't be found, so the plugin can't tell which folders they use","Check the stacks folder in Compose Manager's settings, and that its disk is mounted, then try again",$unread)
    : appdataCleanupNgExplain("","A Docker Compose stack can't be fully read, so the plugin can't tell which folders it uses","Fix or remove the stack in Compose Manager, then try again",$unread);
  if ( $unread ) return null;
  $stacks = array("Compose stacks"=>$paths);
  foreach ( $rootBound as $name ) $stacks[$name." (Compose stack)"] = appdataCleanupNgAppdataRoots();
  return $stacks;
}

# everything that uses folders: its name on the page, its host paths, and the problem and next step a refusal of one gives
# (see appdataCleanupNgExplain); null, with $why for the user, when some of it can't be read
function appdataCleanupNgFolderUsers($containers,&$why = null) {
  $why = appdataCleanupNgSettingsRefusal("The ignore list","which folders to leave alone");
  $ignored = appdataCleanupNgReadIgnoreList();
  if ( $ignored === null ) return null;
  $volumes = appdataCleanupNgVolumes($why);
  if ( $volumes === null ) return null;
  $why = appdataCleanupNgSettingsRefusal("Unraid's Docker settings","where Docker keeps its storage");
  $docker = appdataCleanupNgReadSettings("/boot/config/docker.cfg");
  if ( empty($docker['DOCKER_IMAGE_FILE']) ) return null;   # Docker runs, so they name it
  $why = appdataCleanupNgExplain("","Docker keeps its own storage right in the appdata share, so the plugin can't tell which folders are Docker's","Change where Docker keeps it in Settings, Docker, then try again");
  if ( appdataCleanupNgIsAppdataRoot($docker['DOCKER_IMAGE_FILE']) ) return null;
  $why = appdataCleanupNgSettingsRefusal("Unraid's VM settings","which folders the VMs use");
  $service = appdataCleanupNgReadSettings("/boot/config/domain.cfg");
  if ( empty($service['SERVICE']) && is_file("/boot/config/domain.cfg") ) return null;   # no such file: the VM service was never set up
  $vms = appdataCleanupNgVms(( $service['SERVICE'] ?? "" ) === "enable" || appdataCleanupNgIsAppdataRoot($service['DOMAINDIR'] ?? ""));
  $why = appdataCleanupNgExplain("","The settings of the VMs can't be read, so the plugin can't tell which folders they use","Check in Settings, VM Manager that the VM service runs, then try again");
  if ( $vms === null ) return null;
  $stacks = appdataCleanupNgStacks($why);
  if ( $stacks === null ) return null;
  $names = array_column(appdataCleanupNgTopFolders(),"Name");
  $why = appdataCleanupNgSettingsRefusal("The User Scripts","which folders they use");
  $scripts = appdataCleanupNgUserScripts($names);
  if ( $scripts === null ) return null;
  $why = appdataCleanupNgSettingsRefusal("Mover Tuning's settings","which folders it uses");
  $moverTuning = appdataCleanupNgMoverTuningPaths($names);
  if ( $moverTuning === null ) return null;
  $users = array();
  # $list is name => host paths; %s in the texts stands for the name
  $add = function($list,$called,$problem,$next) use (&$users) {
    foreach ( $list as $name => $paths ) {
      $user = str_replace("%s",$name,array("name"=>$called,"problem"=>$problem,"next"=>$next));
      $users[] = $user + array("paths"=>appdataCleanupNgAbsolutePaths($paths));
    }
  };
  # before the containers: one that a stack made comes back until the stack is gone
  $add($stacks,"%s","A Compose stack uses this folder, so it was kept","To delete it, remove the stack, or its mapping, in Compose Manager first");
  $add($containers,"%s","%s is installed and uses this folder, so it was kept","To delete it, remove %s, or its mapping, first");
  $add($volumes,"%s (Docker volume)","The Docker volume %s uses this folder, so it was kept","If nothing needs that volume any more, run docker volume rm %s, then try again");
  $add($vms,"%s (VM)","The VM %s uses this folder, so it was kept","To delete it, remove the VM, or change its settings, first");
  $add(array(array($docker['DOCKER_IMAGE_FILE'])),"Docker","Docker keeps its own storage in it","Change where Docker keeps it in Settings, Docker, first");
  $places = array($service['IMAGE_FILE'] ?? "",$service['DOMAINDIR'] ?? "",$service['MEDIADIR'] ?? "",$service['VIRTIOISO'] ?? "");
  $add(array($places),"VM service","The VM service keeps its own storage in it","Change where it keeps it in Settings, VM Manager, first");
  $add($scripts,"%s (User Script)","The User Script %s names this folder, so it was kept","To delete it, remove the script, or take this folder out of it, in User Scripts first");
  $add(array($moverTuning),"Mover Tuning","Mover Tuning's settings name this folder, so it was kept","To delete it, take the path out of Mover Tuning's settings first");
  foreach ( array_keys($ignored) as $path ) $add(array($path=>array($path)),"The ignore list","%s is on the ignore list","Take it off that list first, if nothing needs it");
  return $users;
}

# names of the $users with a path that covers a whole appdata root, so they can reach every folder; the ignore list reaches none
function appdataCleanupNgRootMounters($users) {
  $names = array();
  foreach ( $users as $user ) {
    if ( $user['name'] !== "The ignore list" && array_filter($user['paths'],"appdataCleanupNgCoversAppdataRoot") ) $names[] = $user['name'];
  }
  return $names;
}

# the folders in use, canonical path => its user. A path that holds a whole appdata root (a backup tool's mount of /mnt/user)
# says nothing about one folder, so it is left out
function appdataCleanupNgInUse($users) {
  $roots = array();
  foreach ( appdataCleanupNgAppdataRoots() as $root ) $roots = array_merge($roots,appdataCleanupNgPathViews($root));
  $inUse = array();
  foreach ( $users as $user ) {
    foreach ( $user['paths'] as $path ) foreach ( appdataCleanupNgPathViews($path) as $view ) {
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
