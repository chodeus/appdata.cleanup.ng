<?PHP
# Which appdata folders removed apps may have left behind: the ones saved templates name and, for the extra scan, the rest.

# the appdata folders the template $files name, those that are there: canonical path => app, path as the template has it, and
# whether it is the app's own (its /config). A folder that two apps name goes by the one whose own it is
function appdataCleanupNgTemplateFolders($files) {
  $folders = array();
  foreach ( $files as $file ) {
    $o = readXmlFile($file);
    foreach ( $o ? appdataCleanupNgTemplateConfigs($o) : array() as $config ) {
      list($path,$own) = appdataCleanupNgTemplatePath($config) ?? array("",false);
      $key = appdataCleanupNgCanon($path);
      if ( ! is_dir(appdataCleanupNgWholeFolder($path)) || ( isset($folders[$key]) && ( $folders[$key]['own'] || ! $own ) ) ) continue;
      $folders[$key] = array("Name"=>$o['Name'] ?? "","HostDir"=>$path,"own"=>$own);
    }
  }
  return $folders;
}

# the $folders without the borrowed ones: not the app's own, and beside the own folder of other apps only
function appdataCleanupNgWithoutBorrowed($folders) {
  $owners = array();   # folder right under the appdata share => the apps that have their own in it
  foreach ( $folders as $path => $folder ) if ( $folder['own'] ) $owners[appdataCleanupNgAppdataFolderOf($path)][$folder['Name']] = true;
  return array_filter($folders,function($folder,$path) use ($owners) {
    $apps = $owners[appdataCleanupNgAppdataFolderOf($path)] ?? array();
    return ! $apps || isset($apps[$folder['Name']]);
  },ARRAY_FILTER_USE_BOTH);
}

# the folders right in the $places where the appdata share is, canonical path => name and path
function appdataCleanupNgTopFolders($places) {
  $folders = array();
  foreach ( $places as $place ) {
    foreach ( @scandir($place) ?: array() as $name ) {
      if ( $name[0] !== "." ) $folders += array(appdataCleanupNgCanon($place."/".$name) => array("Name"=>$name,"HostDir"=>$place."/".$name));
    }
  }
  return $folders;
}

# what speaks against a delete of $folder: its problem and next step, see appdataCleanupNgExplain(), or null. $taken: canonical
# path => what holds it, see appdataCleanupNgInUse(). $real becomes the same folder through no link, for the delete to take
function appdataCleanupNgObjection($folder,$taken,&$real = null) {
  $yourself = "Delete it yourself if you're sure nothing needs it";
  if ( ! appdataCleanupNgPathWithinAppdata($folder) ) return array("problem"=>"Outside the appdata share, so this plugin won't delete it","next"=>$yourself);
  $real = @realpath($folder);
  if ( $real === false ) return array("problem"=>"Already gone","next"=>"Reload the page");
  # a link would pass the checks under its own name while rm or zfs acts on its target
  if ( appdataCleanupNgIsLinked($folder) || ! appdataCleanupNgPathWithinAppdata($real) ) return array("problem"=>"A link on this path leads to ".$real.", so this plugin won't delete it","next"=>$yourself);
  $hidden = appdataCleanupNgZfsNotMounted($real);
  if ( $hidden !== "" ) return array("problem"=>"The ZFS dataset ".$hidden." isn't mounted, so its files don't show here","next"=>"Mount it with ".appdataCleanupNgZfsCommand("mount",$hidden).", then try again");
  return appdataCleanupNgUsedBy(appdataCleanupNgPathViews($real),$taken);
}

# the $folders nothing speaks against: the ones to offer
function appdataCleanupNgFree($folders,$taken) {
  return array_filter($folders,function($folder) use ($taken) { return ! appdataCleanupNgObjection(appdataCleanupNgWholeFolder($folder['HostDir']),$taken,$real) && is_dir($real); });
}

# of two $folders one inside the other only one: the outer when it is an app's own and the inner isn't, else the inner
function appdataCleanupNgWithoutNested($folders) {
  $rows = $folders;
  foreach ( $folders as $outer => $o ) foreach ( $folders as $inner => $i ) {
    if ( $inner !== $outer && appdataCleanupNgPathUnder($inner,$outer) ) unset($rows[$o['own'] && ! $i['own'] ? $inner : $outer]);
  }
  return $rows;
}
