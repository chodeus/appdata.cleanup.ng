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
require_once("/usr/local/emhttp/plugins/appdata.cleanup.ng/include/leftovers.php");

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
  # opt-in: stale templates (saved templates with no installed container), which only the containers decide
  $staleList = getPost("stale","no") === "yes" ? appdataCleanupNgStaleList(array_keys($containers)) : "";
  $users = appdataCleanupNgFolderUsers($containers,$why);
  if ( $users === null ) {
    appdataCleanupNgLog("scan offered nothing (fail closed): ".$why,LOG_WARNING);
    echo "<div class='acng-empty'>".nl2br(appdataCleanupNgHtml($why))."</div>".$staleList;
    break;
  }
  # folders claimed by docker-compose stacks (Compose Manager), incl. 'down' stacks, are in use too
  $composeProtected = appdataCleanupNgInUseByStacks($composeUncertain,$composeRootBound);
  $inUse = appdataCleanupNgInUse($users);
  $taken = $composeProtected + $inUse;
  $named = appdataCleanupNgTemplateFolders($all_files);
  $availableVolumes = appdataCleanupNgWithoutNested(appdataCleanupNgFree(appdataCleanupNgWithoutBorrowed($named),$taken));

  # opt-in: filesystem scan for template-less folders not covered by any template, container, or compose stack
  $fsOrphans = array();
  $fsScanSkipped = "";
  if ( getPost("fsscan","no") === "yes" ) {
    if ( $composeUncertain ) {
      $fsScanSkipped = appdataCleanupNgExplain("","A Docker Compose stack can't be fully read, so the scan can't tell which folders are in use","Fix or remove the stack in Compose Manager",$composeUncertain);
      appdataCleanupNgLog("fsscan skipped (fail closed): ".$fsScanSkipped,LOG_WARNING);
    } else $fsOrphans = appdataCleanupNgFree(appdataCleanupNgTopFolders(),$taken + $named);
  }

  # log one line per scan so "nothing showed up" is diagnosable without UI noise
  $others = array();   # what else than containers holds folders back
  foreach ( $inUse as $path => $user ) if ( ! isset($containers[$user['name']]) && appdataCleanupNgPathWithinAppdata($path) ) $others[$user['name']] = true;
  appdataCleanupNgLog(sprintf("scan - templates=%d, docker_containers=%d, compose_protected=%d, also_in_use_by=%s, offered=%d, fs_offered=%d%s",
    count($all_files), count($containers), count($composeProtected), $others ? implode(" + ",array_keys($others)) : "none", count($availableVolumes), count($fsOrphans),
    is_dir("/var/lib/docker/tmp") ? "" : " [docker service not running]"));

  $renderRow = function($volume,$noTemplate=false) {
    $folder = appdataCleanupNgWholeFolder($volume['HostDir']);   # what a delete takes
    $sizeLabel = appdataCleanupNgFormatBytes(appdataCleanupNgFolderSizeBytes($folder));
    $zfs = appdataCleanupNgResolveZfsDataset($folder);
    $badges = "";
    if ( $zfs !== "" ) $badges .= "<span class='acng-zfs' title='ZFS dataset: ".appdataCleanupNgHtml($zfs)."'>ZFS</span>";
    if ( $noTemplate ) $badges .= "<span class='acng-notpl' title='No saved template references this folder'>no template</span>";
    $posted = appdataCleanupNgUrlPath($folder);
    $zfsAttr = $zfs !== "" ? " data-zfs='1'" : "";
    return "<div class='acng-row'>"
         . "<label class='acng-rowmain'>"
         . "<input type='checkbox' class='appdata' value='".$posted."'".$zfsAttr.">"
         . "<span class='acng-app'>".appdataCleanupNgHtml($volume['Name']).$badges."</span>"
         . "<span class='acng-path'>".appdataCleanupNgHtml($volume['HostDir'])."</span>"
         . "<span class='acng-size'>".appdataCleanupNgHtml($sizeLabel)."</span>"
         . "</label>"
         . "<a href='#' class='acng-browse' data-path='".$posted."' aria-expanded='false' onclick='browseThis(this);return false;' title='Show what is in this folder'>browse</a>"
         . "<span class='acng-ignore' data-path='".$posted."' onclick='ignoreThis(this)' title='Never offer this folder'>ignore</span>"
         . "</div>";
  };

  if ( $fsScanSkipped !== "" ) {
    echo "<div class='acng-empty'>&#9888; ".nl2br(appdataCleanupNgHtml($fsScanSkipped))."</div>";
  }
  if ( empty($availableVolumes) && empty($fsOrphans) ) {
    echo "<div class='acng-empty'>No orphaned appdata folders found.</div>";
  } else {
    echo "<div class='acng-list'>";
    # what can reach a whole appdata root is named here: whether it uses one of the folders can't be told
    $stacks = array_map(function($name) { return $name." (Compose stack)"; },$composeRootBound);
    $rootMounters = array_merge(appdataCleanupNgRootMounters($users),$stacks);
    if ( $rootMounters ) echo "<div class='acng-section'>&#9888; ".appdataCleanupNgHtml(implode(", ",$rootMounters))." can reach appdata folders through a whole-share mount. Check that none of these folders is theirs.</div>";
    foreach ($availableVolumes as $volume) echo $renderRow($volume);
    if ( ! empty($fsOrphans) ) {
      echo "<div class='acng-section'>&#9888; No saved template &mdash; found by filesystem scan. Verify carefully before deleting.</div>";
      foreach ($fsOrphans as $volume) echo $renderRow($volume,true);
    }
    echo "</div>";
  }

  $ignored = array_keys(appdataCleanupNgReadIgnoreList() ?? array());
  if ( ! empty($ignored) ) {
    echo "<div class='acng-ignored'><div class='acng-sub'>Ignored (never offered):</div>";
    foreach ($ignored as $ip) {
      echo "<div class='acng-irow'><span class='acng-ipath'>".appdataCleanupNgHtml($ip)."</span>"
         . "<span class='acng-unignore' data-path='".appdataCleanupNgUrlPath($ip)."' onclick='unignoreThis(this)'>remove</span></div>";
    }
    echo "</div>";
  }

  echo $staleList;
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
  # confirms. Re-check against what uses folders now and the compose set instead of trusting it.
  $inUseNow = appdataCleanupNgInUseByStacks($composeUncertainDel) + appdataCleanupNgInUse($users);
  # fail closed: a stack that can't be fully read (see appdataCleanupNgComposeReferencedPaths) means the
  # protected set is incomplete, so we cannot prove a stopped stack is not being deleted
  if ( $composeUncertainDel ) {
    appdataCleanupNgLog("deleteAppdata refused: compose protection incomplete (".implode("; ",$composeUncertainDel).")",LOG_WARNING);
    echo appdataCleanupNgExplain("","A Docker Compose stack can't be fully read, so a stopped stack can't be ruled out","Fix or remove the stack in Compose Manager, then try again",$composeUncertainDel);
    break;
  }
  $refused = array();
  $partly = 0;   # folders rm got partway through: they are listed, but not counted as untouched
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
        $refused[] = appdataCleanupNgExplain($path,"A ZFS dataset, and ZFS dataset deletion is off","Tick \"Allow ZFS dataset deletion\" in the Danger Zone, then try again");
        continue;
      }
      $r = appdataCleanupNgZfsDestroy($dataset);
      if ( $r['ok'] ) {
        appdataCleanupNgLog("zfs destroy".($r['recursive'] ? " -r" : "")." ".$dataset,LOG_INFO);
      } else {
        appdataCleanupNgLog("zfs destroy failed for ".$dataset.": ".$r['message'],LOG_WARNING);
        # mountpoints are anyone's to name: Explain puts each on one line of its own
        if ( isset($r['outside']) ) $refused[] = appdataCleanupNgExplain($path,"Not destroyed: zfs destroy -r would also destroy these child datasets, which are outside this folder",
          "Check them with zfs list -r ".$dataset.", destroy or move them yourself, then try again",$r['outside']);
        else if ( isset($r['blocked']) ) $refused[] = appdataCleanupNgExplain($path,"Not destroyed: ".$r['blocked'],"Try again, or check them with zfs list -r ".$dataset);
        else $refused[] = appdataCleanupNgExplain($path,"Not destroyed: zfs destroy failed","If the dataset is busy, stop what uses it, then try again",array_filter(array($r['message']),"strlen"));
      }
      continue;
    }
    # never rm -rf across a mount boundary that isn't a recognized dataset
    if ( appdataCleanupNgIsMountPoint($real) ) {
      $refused[] = appdataCleanupNgExplain($path,"A mount point (a share, disk or remote mount), not a ZFS dataset this plugin knows","Unmount it first, or delete it yourself");
      continue;
    }
    # rm -rf would also empty a filesystem mounted further inside (a child dataset, a bind mount)
    $inner = appdataCleanupNgMountsInside($real);
    if ( $inner === null || $inner ) {
      $refused[] = $inner === null ? appdataCleanupNgExplain($path,"The mount table can't be read, so a mount inside it can't be ruled out","Try again")
        : appdataCleanupNgExplain($path,"Another filesystem is mounted inside it","Unmount or delete that first, then try again",array($inner[0]));
      continue;
    }
    $rmOut = array(); $rmRc = 1;
    exec("rm -rf ".appdataCleanupNgShellPath($real)." 2>&1",$rmOut,$rmRc);
    if ( $rmRc !== 0 || @file_exists($real) ) {
      # rm names the blocker (busy, permission); one clean line, since it can echo hostile file names
      $partly++;
      @unlink(appdataCleanupNgSizeCacheFile());   # the sizes in it are from before
      $refused[] = appdataCleanupNgExplain($path,"Not fully deleted","A file may be in use or read-only. Check the System Log, then try again",array_slice($rmOut,0,3));
    }
  }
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
    if ( ! isset($staleFiles[$f]) ) { $refusedTpl[] = appdataCleanupNgExplain(basename($f),"Not a stale template any more","Reload the page"); continue; }
    if ( appdataCleanupNgDeleteTemplate($f) ) $n++;
    else $refusedTpl[] = appdataCleanupNgExplain(basename($f),"Delete failed","Check the System Log, then try again");
  }
  appdataCleanupNgLog("deleted ".$n." stale template(s)".( $refusedTpl ? ", refused: ".implode(", ",$refusedTpl) : "" ),LOG_INFO);
  if ( ! empty($refusedTpl) ) { echo "refused ".count($refusedTpl)." of ".count($files).":\n".implode("\n\n",$refusedTpl); break; }
  echo "deleted ".$n;
  break;


}
?>
