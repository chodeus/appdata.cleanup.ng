<?PHP

###############################################################
#                                                             #
# Community Applications copyright 2015-2024, Andrew Zawadzki #
#                                                             #
###############################################################

require_once("/usr/local/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php");
require_once("/usr/local/emhttp/plugins/community.applications/include/helpers.php");
require_once("/usr/local/emhttp/plugins/appdata.cleanup.ng/include/helpers.php");
require_once("/usr/local/emhttp/plugins/appdata.cleanup.ng/include/inuse.php");
require_once("/usr/local/emhttp/plugins/appdata.cleanup.ng/include/scripts.php");
require_once("/usr/local/emhttp/plugins/appdata.cleanup.ng/include/leftovers.php");
require_once("/usr/local/emhttp/plugins/appdata.cleanup.ng/include/zfsdestroy.php");

switch ($_POST['action']) {

case 'getOrphanAppdata':
	libxml_use_internal_errors(true);
  $all_files = glob("/boot/config/plugins/dockerMan/templates-user/*.xml");
  $containers = appdataCleanupNgContainers($why);
  # fail closed: if Docker is stopped OR running-but-unreachable, the in-use set is untrustworthy -> offer nothing rather than risk a live folder
  if ( $containers === null ) {
    appdataCleanupNgLog("docker service not running or unreachable during scan; offered nothing (fail closed)",LOG_WARNING);
    echo "<div class='acng-empty'>Docker isn't running (or its engine can't be reached), so in-use appdata can't be determined. Nothing is being offered, to avoid deleting folders that are actually in use. Reload once Docker is responsive.</div>";
    break;
  }
  # opt-in: the saved templates with no installed container, which only the containers decide
  $stale = getPost("stale","no") === "yes";
  $users = appdataCleanupNgFolderUsers($containers,$why);
  if ( $users === null ) {
    appdataCleanupNgLog("scan offered nothing (fail closed): ".$why,LOG_WARNING);
    echo "<div class='acng-empty'>".nl2br(appdataCleanupNgHtml($why))."</div>".( $stale ? appdataCleanupNgStaleList(array_keys($containers)) : "" );
    break;
  }
  $inUse = appdataCleanupNgInUse($users);
  $named = appdataCleanupNgTemplateFolders($all_files);
  $availableVolumes = appdataCleanupNgWithoutNested(appdataCleanupNgFree(appdataCleanupNgWithoutBorrowed($named),$inUse));
  # the other folders in the appdata share that nothing uses: listed only when asked for, as no template says what they are
  $unknown = appdataCleanupNgFree(appdataCleanupNgTopFolders(appdataCleanupNgAppdataRoots()),$inUse + $named);
  $fsOrphans = getPost("fsscan","no") === "yes" ? $unknown : array();

  # log one line per scan so "nothing showed up" is diagnosable without UI noise
  $others = array();   # what else than containers holds folders back
  foreach ( $inUse as $path => $user ) if ( ! isset($containers[$user['name']]) && appdataCleanupNgPathWithinAppdata($path) ) $others[$user['name']] = true;
  appdataCleanupNgLog(sprintf("scan - templates=%d, docker_containers=%d, also_in_use_by=%s, offered=%d, fs_offered=%d%s",
    count($all_files), count($containers), $others ? implode(" + ",array_keys($others)) : "none", count($availableVolumes), count($fsOrphans),
    is_dir("/var/lib/docker/tmp") ? "" : " [docker service not running]"));

  $renderRow = function($volume,$known=true) use ($containers) {
    $folder = appdataCleanupNgWholeFolder($volume['HostDir']);   # what a delete takes
    $sizeLabel = appdataCleanupNgFormatBytes(appdataCleanupNgFolderSizeBytes($folder));
    $zfs = appdataCleanupNgResolveZfsDataset($folder);
    $path = appdataCleanupNgUrlPath($folder);
    $lookFirst = $known && $containers ? "" : " acng-look";   # Select All leaves it out
    $warning = trim(( $known ? "" : "The plugin can't tell what this is. " ).( $zfs === "" ? "" : "Any snapshots of it are deleted too." ));
    return "<div class='acng-row'>"
         . "<label class='acng-rowmain'>"
         . "<input type='checkbox' class='appdata".$lookFirst."' value='".$path."' data-warning='".appdataCleanupNgHtml($warning)."'".( $zfs === "" ? "" : " data-zfs='1'" ).">"
         . "<span class='acng-app'>".appdataCleanupNgHtml($volume['Name']).( $zfs === "" ? "" : "<span class='acng-zfs' title='ZFS dataset ".appdataCleanupNgHtml($zfs).". Deleting it also deletes any snapshots of it.'>ZFS</span>" )."</span>"
         . "<span class='acng-path'>".appdataCleanupNgHtml($folder)."</span>"
         . "<span class='acng-size'>".appdataCleanupNgHtml($sizeLabel)."</span>"
         . "</label>"
         . "<a href='#' class='acng-browse' data-path='".$path."' aria-expanded='false' onclick='browseThis(this);return false;' title='Show what is in this folder'><i class='fa fa-fw fa-folder-o'></i>Browse</a>"
         . "<a href='#' class='acng-ignore' data-path='".$path."' onclick='ignoreThis(this);return false;' title='Never offer this folder'><i class='fa fa-fw fa-eye-slash'></i>Ignore</a>"
         . "</div>";
  };
  $section = function($text) { return "<div class='acng-section'>&#9888; ".appdataCleanupNgHtml($text)."</div>"; };

  if ( ! $availableVolumes && ! $fsOrphans ) {
    echo "<div class='acng-empty'>No leftover folders found.".( $unknown ? " The first box above lists ".count($unknown)." more that the plugin can't match to an app." : "" )."</div>";
  } else {
    echo "<div class='acng-list'>";
    if ( ! $containers ) echo $section("Docker has no apps right now, so every app's folder looks left over. Setting Docker up again? Install your apps first.");
    $rootMounters = appdataCleanupNgRootMounters($users);
    $one = count($rootMounters) === 1;
    if ( $rootMounters ) echo $section(appdataCleanupNgAnd($rootMounters)." can open all of appdata, so the plugin can't tell if ".( $one ? "it uses" : "they use" )." a folder below. Keep any folder you set ".( $one ? $rootMounters[0] : "them" )." to use.");
    foreach ($availableVolumes as $volume) echo $renderRow($volume);
    if ( $fsOrphans ) echo $section(count($fsOrphans) === 1 ? "The plugin can't tell what this is. Look inside before you delete it." : "The plugin can't tell what these are. Look inside before you delete one.");
    foreach ($fsOrphans as $volume) echo $renderRow($volume,false);
    echo "</div>";
  }

  $ignored = array_keys(appdataCleanupNgReadIgnoreList() ?? array());
  if ( ! empty($ignored) ) {
    echo "<div class='acng-ignored'><div class='acng-sub'>Ignored (never offered):</div>";
    foreach ($ignored as $ip) {
      echo "<div class='acng-irow'><span class='acng-ipath'>".appdataCleanupNgHtml($ip)."</span>"
         . "<a href='#' class='acng-unignore' data-path='".appdataCleanupNgUrlPath($ip)."' onclick='unignoreThis(this);return false;'><i class='fa fa-fw fa-undo'></i>Offer again</a></div>";
    }
    echo "</div>";
  }

  if ( $stale ) echo appdataCleanupNgStaleList(array_keys($containers),$availableVolumes);
  break;

case "deleteAppdata":
  $folders = (array)($_POST['folders'] ?? array());
  if ( ! $folders ) {   # a page from before an update sends "paths": not encoded, and not always the folder that goes
    appdataCleanupNgLog("deleteAppdata refused: the page is from before an update",LOG_WARNING);
    echo appdataCleanupNgExplain("","This page is out of date","Reload the page, then try again");
    break;
  }
  $zfsEnabled = getPost("zfs","no") === "yes";
  # if what uses folders now can't be read, refuse (fail closed) rather than trust the client's submitted paths
  $containers = appdataCleanupNgContainers($why);
  $users = $containers === null ? null : appdataCleanupNgFolderUsers($containers,$why);
  if ( $users === null ) {
    appdataCleanupNgLog("deleteAppdata refused: ".$why,LOG_WARNING);
    echo $why; break;
  }
  # The scan that produced these paths is a snapshot; a container can start before the user
  # confirms. Re-check against what uses folders now instead of trusting it.
  $inUseNow = appdataCleanupNgInUse($users);
  $refused = array();
  $partly = 0;   # folders a delete got partway through: they are listed, but not counted as untouched
  foreach ($folders as $path) {
    $path = rawurldecode((string)$path);   # from appdataCleanupNgUrlPath()
    if ( $path === "" ) { $refused[] = appdataCleanupNgExplain("(empty path)","The page sent an empty path","Reload the page and try again"); continue; }
    # a forged value must never reach syslog or the reply verbatim
    if ( appdataCleanupNgHasControlChars($path) ) { $refused[] = appdataCleanupNgExplain("(invalid path)","The page sent a path with control characters","Reload the page and try again"); continue; }
    $objection = appdataCleanupNgObjection($path,$inUseNow,$real);   # from here on only $real, which it checked
    if ( $objection ) { $refused[] = appdataCleanupNgExplain($path,$objection['problem'],$objection['next']); continue; }
    # ZFS dataset: must be destroyed, never rm -rf (which empties a mounted dataset)
    $dataset = appdataCleanupNgResolveZfsDataset($real);
    if ( $dataset !== "" ) {
      if ( ! $zfsEnabled ) {
        $refused[] = appdataCleanupNgExplain($path,"A ZFS dataset, and the box for those isn't ticked","Tick \"Also delete folders marked ZFS\", then try again");
        continue;
      }
      $why = appdataCleanupNgZfsDestroy($dataset);
      if ( isset($why['partly']) ) $partly++;
      if ( $why ) $refused[] = appdataCleanupNgExplain($path,$why['problem'],$why['next'],$why['details'] ?? array());
      continue;
    }
    # rm -rf would also empty a filesystem mounted at the folder or in it (a remote share, a child dataset, a bind mount)
    $mounts = appdataCleanupNgMountsInside($real);
    if ( $mounts === null ) { $refused[] = appdataCleanupNgExplain($path,"The mount table can't be read, so a mount in it can't be ruled out","Try again"); continue; }
    if ( $mounts ) {
      $why = appdataCleanupNgMountedIn($real,$mounts);
      $refused[] = appdataCleanupNgExplain($path,$why['problem'],$why['next'],$why['details']);
      continue;
    }
    $snapshot = appdataCleanupNgReadOnlySubvolume($real);
    if ( $snapshot !== "" ) {
      $refused[] = appdataCleanupNgExplain($snapshot,"It is a Btrfs subvolume, not a plain folder","Delete it yourself, if nothing needs it");
      continue;
    }
    $rmOut = array(); $rmRc = 1;
    exec("rm -rf ".appdataCleanupNgShellPath($real)." 2>&1",$rmOut,$rmRc);
    if ( $rmRc !== 0 || @file_exists($real) ) {
      $partly++;
      $why = appdataCleanupNgNotAllGone($rmOut);
      $refused[] = appdataCleanupNgExplain($path,$why['problem'],$why['next'],$why['details']);
      continue;
    }
    appdataCleanupNgLog("deleted folder ".$real);
  }
  if ( $partly ) @unlink(appdataCleanupNgSizeCacheFile());   # the sizes in it are from before
  if ( ! empty($refused) ) {
    appdataCleanupNgLog("refused/failed delete: ".implode(", ",$refused),LOG_WARNING);
    echo "refused ".(count($refused)-$partly)." of ".count($folders).":\n".implode("\n\n",$refused);
    break;
  }
  echo "deleted";
  break;

case "peekFile":
  $peek = appdataCleanupNgPeek(rawurldecode((string)($_POST['path'] ?? "")));
  if ( $peek === null ) { echo "<div class='acng-peekinfo'>This file can't be shown.</div>"; break; }
  echo "<div class='acng-peekinfo'><span>".str_replace(" - ","</span> - <span>",appdataCleanupNgHtml($peek['info']))."</span></div>";   # a narrow screen wraps between the facts, not inside the date
  if ( $peek['text'] !== null ) echo "<pre>\n".appdataCleanupNgHtml($peek['text'])."</pre>";   # HTML drops the newline after <pre>
  break;

case "captureDiagnostics":
  echo appdataCleanupNgBuildDiagnostics();
  break;

case "ignorePath":
  echo appdataCleanupNgAddIgnore(rawurldecode((string)($_POST['path'] ?? ""))) ? "ok" : "failed";
  break;

case "unignorePath":
  echo appdataCleanupNgRemoveIgnore(rawurldecode((string)($_POST['path'] ?? ""))) ? "ok" : "failed";
  break;

case "deleteTemplates":
  $files = ( isset($_POST['files']) && is_array($_POST['files']) ) ? $_POST['files'] : explode("*",(string)getPost("files",""));
  # staleness can only be judged from the live container list; if we can't read it, refuse (fail closed) rather than
  # treat an empty list as "everything is stale" and delete the saved config of a running app
  $containers = appdataCleanupNgContainers($why);
  if ( $containers === null ) {
    appdataCleanupNgLog("deleteTemplates refused: ".$why,LOG_WARNING);
    echo $why; break;
  }
  $staleFiles = array();
  foreach ( appdataCleanupNgStaleTemplates(array_keys($containers)) as $t ) $staleFiles[$t['file']] = true;
  $n = 0; $refusedTpl = array();
  foreach ( $files as $f ) {
    $f = (string)$f;
    if ( appdataCleanupNgHasControlChars($f) ) { $refusedTpl[] = appdataCleanupNgExplain("(invalid template path)","The page sent a path with control characters","Reload the page and try again"); continue; }
    if ( ! isset($staleFiles[$f]) ) { $refusedTpl[] = appdataCleanupNgExplain(basename($f),"It is gone, or its app is installed now","Reload the page"); continue; }
    if ( ! appdataCleanupNgDeleteTemplate($f) ) { $refusedTpl[] = appdataCleanupNgExplain(basename($f),"Delete failed","Check the System Log, then try again"); continue; }
    $n++;
    appdataCleanupNgLog("deleted template ".basename($f));
  }
  if ( $refusedTpl ) {
    appdataCleanupNgLog("refused/failed template delete: ".implode(", ",$refusedTpl),LOG_WARNING);
    echo "refused ".count($refusedTpl)." of ".count($files).":\n".implode("\n\n",$refusedTpl);
    break;
  }
  echo "deleted ".$n;
  break;


}
?>
