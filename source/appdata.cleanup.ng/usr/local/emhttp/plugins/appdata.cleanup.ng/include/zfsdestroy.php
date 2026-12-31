<?PHP
# Destroying the ZFS dataset a folder is. zfs destroy -r takes the snapshots, and unmounts, before it finds that something still
# holds the dataset. So that is looked for first, and what was unmounted is mounted again when the dataset stays

# runs zfs $command on $name: "" when it worked, else what zfs said
function appdataCleanupNgZfsRun($command,$name) {
  $said = array(); $rc = 1;
  @exec("zfs ".$command." ".escapeshellarg($name)." 2>&1",$said,$rc);
  return $rc === 0 ? "" : "zfs ".$command.": ".implode(" ",$said);
}

# the dataset $ds and all in it, name => array(name, mountpoint property, type, its clones, holds on it); null when zfs can't list it
function appdataCleanupNgZfsTree($ds) {
  $rows = array(); $rc = 1;
  @exec("zfs list -H -r -t all -o name,mountpoint,type,clones,userrefs ".escapeshellarg($ds)." 2>/dev/null",$rows,$rc);
  $tree = array();
  foreach ( $rows as $row ) {
    $fields = explode("\t",$row);
    if ( count($fields) !== 5 ) return null;   # a row we can't read may be the one that matters
    $tree[$fields[0]] = $fields;
  }
  return $rc === 0 ? $tree : null;
}

# destroys the dataset $ds. Null when it and its folder are gone, else why not: the problem, next step and details of a
# refusal (see appdataCleanupNgExplain), and "partly" when some of it is gone all the same
function appdataCleanupNgZfsDestroy($ds) {
  $tree = appdataCleanupNgZfsTree($ds);
  $live = appdataCleanupNgZfsLiveMounts();
  $why = appdataCleanupNgZfsObjection($ds,$tree,$live);
  if ( $why ) return $why;
  $places = array();   # mount point => dataset; zfs unmount takes a dataset's own snapshot views along
  foreach ( array_intersect_key($live,$tree) as $name => $at ) if ( strpos($name,"@") === false ) $places[$at[0]] = $name;
  krsort($places,SORT_STRING);   # the inner ones first
  $unmounted = array();
  foreach ( $places as $name ) {
    $said = appdataCleanupNgZfsRun("unmount",$name);
    if ( $said !== "" ) { $why = appdataCleanupNgZfsBusy($tree,$said); break; }
    $unmounted[] = $name;
  }
  # a container that doesn't follow this server's mounts still has it
  $users = $why ? array() : appdataCleanupNgProcessNames(array_keys(appdataCleanupNgZfsSeenBy($tree)));
  if ( $users ) $why = appdataCleanupNgZfsOpenIn($users);
  if ( ! $why ) {
    $command = count($tree) > 1 ? "destroy -r" : "destroy";
    $said = appdataCleanupNgZfsRun($command,$ds);
    if ( $said === "" ) {
      appdataCleanupNgLog("zfs ".$command." ".$ds);
      $folder = $tree[$ds][1]; $out = array();
      @exec("rmdir ".appdataCleanupNgShellPath($folder)." 2>&1",$out);   # zfs leaves it when that mountpoint is the dataset's own setting, not inherited
      if ( ! @file_exists($folder) ) return null;
      if ( @scandir($folder) === array(".","..") ) return appdataCleanupNgNotAllGone($out);
      return array("problem"=>"The dataset is deleted, but files that were hidden under it are still in the folder","next"=>"Look inside, then delete the folder too if nothing needs them","partly"=>true);
    }
    $left = appdataCleanupNgZfsTree($ds) ?? $tree;
    $gone = array_keys(array_diff_key($tree,$left));
    $unmounted = array_intersect($unmounted,array_keys($left));
    $why = appdataCleanupNgZfsSaid($said);
    if ( $gone ) $why = array("problem"=>"Only partly destroyed","partly"=>true,"details"=>array($said,"Gone: ".appdataCleanupNgSome($gone))) + $why;
  }
  foreach ( array_reverse($unmounted) as $name ) {
    $said = appdataCleanupNgZfsRun("mount",$name);
    if ( $said !== "" ) $why['details'][] = "Its files don't show until it is mounted again. ".$said;
  }
  return $why;
}

# what speaks against destroying $ds before anything is touched, as appdataCleanupNgZfsDestroy() gives it; null when nothing does
function appdataCleanupNgZfsObjection($ds,$tree,$live) {
  $list = appdataCleanupNgZfsCommand("list -t all -r",$ds);
  $folder = appdataCleanupNgPhysical($tree[$ds][1] ?? "");
  $inside = appdataCleanupNgMountsInside($folder);
  if ( $tree === null || $live === null || $inside === null ) return array("problem"=>"Not destroyed: what is in this ZFS dataset could not be checked","next"=>"Try again, or check it with ".$list);
  if ( strpos($ds,"/") === false ) return array("problem"=>"Not destroyed: this is a whole ZFS pool","next"=>"Destroy it yourself if you're sure nothing needs it");
  $outside = appdataCleanupNgZfsOutside($tree,$live,$folder);
  if ( $outside ) return array("problem"=>"Not destroyed: zfs destroy -r would also destroy these, which are outside this folder","next"=>"Check them with ".$list.", destroy or move them yourself, then try again","details"=>$outside);
  $others = array_diff($inside,...array_values(array_intersect_key($live,$tree)));
  if ( $others ) return appdataCleanupNgMountedIn($folder,$others);
  $clones = array_diff(explode(",",implode(",",array_column($tree,3))),array_keys($tree),array("-",""));
  if ( $clones ) return array("problem"=>"Not destroyed: these were cloned from its snapshots and still need it","next"=>"For each one, run zfs promote and its name to keep it, or destroy it yourself, then try again","details"=>array_values($clones));
  $held = array_keys(array_filter($tree,function($fields) { return (int)$fields[4] > 0; }));
  if ( $held ) return array("problem"=>"Not destroyed: these snapshots are on hold","next"=>"See who holds them with zfs holds, release them if nothing needs them, then try again","details"=>$held);
  return null;
}

# what of $tree has its data outside $folder: volumes, unmounted datasets, and what is mounted elsewhere, a snapshot too.
# Judged by where they are mounted now, not the mountpoint property (zfs rename -u moves the property, not the mount).
function appdataCleanupNgZfsOutside($tree,$live,$folder) {
  $outside = array();
  foreach ( $tree as $name => list(,,$type) ) {
    $at = $live[$name] ?? array();
    # physical paths, not canonical: an inherited child sits under its parent, and the /mnt/user view would equate another pool's path
    $elsewhere = array_filter($at,function($place) use ($folder) { return ! appdataCleanupNgPathUnder($place,$folder); });
    if ( $elsewhere ) $outside[] = $name." (mounted at ".implode(", ",$at).")";
    elseif ( ! $at && $type === "volume" ) $outside[] = $name." (a volume)";
    elseif ( ! $at && $type === "filesystem" ) $outside[] = $name." (not mounted)";
  }
  return $outside;
}

# why a dataset of $tree can't be unmounted: what has something in it open, or else what zfs $said
function appdataCleanupNgZfsBusy($tree,$said) {
  $open = array_filter(appdataCleanupNgZfsSeenBy($tree),function($places,$pid) {
    foreach ( array_merge(array("/proc/$pid/cwd","/proc/$pid/root","/proc/$pid/exe"),glob("/proc/$pid/fd/*"),glob("/proc/$pid/map_files/*")) as $link ) {
      $at = (string)@readlink($link);
      foreach ( $places as $place ) if ( appdataCleanupNgPathUnder($at,$place) ) return true;
    }
    return false;
  },ARRAY_FILTER_USE_BOTH);
  return $open ? appdataCleanupNgZfsOpenIn(appdataCleanupNgProcessNames(array_keys($open))) : appdataCleanupNgZfsSaid($said);
}

# the refusals: $users have the folder open, or zfs $said no
function appdataCleanupNgZfsOpenIn($users) {
  $many = count($users) > 1;
  return array("problem"=>preg_replace('/^a /',"A ",appdataCleanupNgSome($users)).( $many ? " have" : " has" )." this folder open","next"=>"Stop ".( $many ? "them" : "it" ).", then try again");
}
function appdataCleanupNgZfsSaid($said) {
  $next = strpos($said," is busy") === false ? "Solve what zfs says, then try again" : "Stop what uses it, or let it finish, then try again";
  return array("problem"=>"Not destroyed","next"=>$next,"details"=>array($said));
}

# up to three of $names as part of a sentence, and how many more there are
function appdataCleanupNgSome($names) {
  $more = count($names) - 3;
  return appdataCleanupNgAnd($more > 0 ? array_merge(array_slice($names,0,3),array($more." more")) : $names);
}

# the processes that see a dataset or snapshot of $tree mounted, pid => where they see it: a container has its own view of the mounts
function appdataCleanupNgZfsSeenBy($tree) {
  $views = array(); $seen = array();
  foreach ( glob("/proc/[0-9]*") as $dir ) {
    $view = @readlink($dir."/ns/mnt")." ".@readlink($dir."/root");   # mountinfo has only what is under the process's own root (a chroot)
    if ( ! isset($views[$view]) ) {
      $live = appdataCleanupNgZfsLiveMounts($dir."/mountinfo");
      if ( $live === null ) continue;   # its main thread has ended, or nothing is mounted under its root (Unraid's dhcpcd)
      $views[$view] = array_merge(array(),...array_values(array_intersect_key($live,$tree)));
    }
    if ( $views[$view] ) $seen[basename($dir)] = $views[$view];
  }
  return $seen;
}

# processes the way the user knows them: a container by its name, else the program
function appdataCleanupNgProcessNames($pids) {
  $names = array();
  foreach ( $pids as $pid ) {
    $program = trim((string)@file_get_contents("/proc/$pid/comm"));
    if ( preg_match('~/docker[/-]([0-9a-f]{64})~',(string)@file_get_contents("/proc/$pid/cgroup"),$m) ) $names[$m[1]] = $names[$m[1]] ?? ltrim(appdataCleanupNgDockerGet("/containers/".$m[1]."/json")['Name'] ?? "a container","/");
    elseif ( $program === "shfs" ) $names[$program] = "a program that uses /mnt/user";
    elseif ( strpos($program,"smbd") === 0 ) $names["smbd"] = "a computer on the network";
    elseif ( $program !== "" ) $names[$pid] = $program." (process ".$pid.")";
  }
  return array_values($names);
}
