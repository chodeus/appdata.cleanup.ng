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
  $users = appdataCleanupNgFolderUsers($containers,$why);
  if ( $users === null ) {
    appdataCleanupNgLog("scan offered nothing (fail closed): ".$why,LOG_WARNING);
    echo "<div class='acng-empty'>".nl2br(htmlspecialchars($why,ENT_QUOTES))."</div>";
    break;
  }
  $inUse = appdataCleanupNgInUse($users);

  $availableVolumes = array();
  $ownedBy = array();   # owning appdata folder (e.g. "kometa") -> app that owns it via its /config mount
  $templateSegs = array();  # every appdata folder any template references (for the optional filesystem scan)
	foreach ( $all_files as $xmlfile) {
		$o = readXmlFile($xmlfile);
		if ( !$o ) continue;
		foreach ( appdataCleanupNgTemplateConfigs($o) as $volumeArray) {
			if ( ! isset($volumeArray['@attributes']) ) {
				continue;
			}
			if ( ($volumeArray['@attributes']['Type'] ?? "") !== "Path" )
				continue;
			$hostDir = (string)($volumeArray['value'] ?? "");
			$target  = (string)($volumeArray['@attributes']['Target'] ?? "");
			if ( $hostDir === "" || $target === "" ) continue;
			$tplSeg = appdataCleanupNgOwnerSegment($hostDir);
			if ( $tplSeg !== "" ) $templateSegs[$tplSeg] = true;
			$volumeList[0] = $hostDir.":".$target;
			if ( findAppdata($volumeList) ) {
				$temp['Name'] = $o['Name'] ?? "";
				$temp['HostDir'] = $hostDir;
				$availableVolumes[$hostDir] = $temp;
				# an app's OWN appdata is its /config mount
				if ( appdataCleanupNgIsConfigTarget($target) ) {
					$seg = appdataCleanupNgOwnerSegment($hostDir);
					if ( $seg !== "" && ! isset($ownedBy[$seg]) ) $ownedBy[$seg] = $temp['Name'];
				}
			}
		}
	}

  foreach ($availableVolumes as $key => $volume) {
    if ( appdataCleanupNgUsedBy(appdataCleanupNgPathViews($volume['HostDir']),$inUse) ) unset($availableVolumes[$key]);
  }

  # drop "borrowed" folders: owned via /config by a different app than the template that surfaced them
  foreach ($availableVolumes as $key => $volume) {
    $seg = appdataCleanupNgOwnerSegment($volume['HostDir']);
    if ( $seg !== "" && isset($ownedBy[$seg]) && $ownedBy[$seg] !== $volume['Name'] ) {
      unset($availableVolumes[$key]);
    }
  }
  
  $temp = $availableVolumes;
  foreach ($availableVolumes as $volume) {
    $userFolder = str_replace("/mnt/cache/","/mnt/user/",$volume['HostDir']);
    
    if ( ! is_dir($userFolder) ) {
      unset($temp[$volume['HostDir']]);
    }
		if ( $userFolder == "/" || $userFolder == "/mnt/" || $userFolder == "/mnt/user/" ) {
			unset($temp[$volume['HostDir']]);
		}
  }
  $availableVolumes = $temp;

  $tempArray = $availableVolumes;
  foreach ( $availableVolumes as $volume ) {
    $flag = false;
    foreach ( $availableVolumes as $testVolume ) {
      if ( $testVolume['HostDir'] == $volume['HostDir'] ) {
        continue; # ie: its the same index in the array;
      }
     $cacheFolder = str_replace("/mnt/user/","/mnt/cache/",$volume['HostDir']);
     $userFolder = str_replace("/mnt/cache/","/mnt/user/",$volume['HostDir']);
      if ( startswith($testVolume['HostDir'],$cacheFolder) || startsWith($testVolume['HostDir'],$userFolder) ) {
        $flag = true;
        break;
      }
    }
    if ( $flag ) {
      unset($tempArray[$volume['HostDir']]);
    }
  }
  $availableVolumes = $tempArray;

  # remove folders claimed by docker-compose stacks (Compose Manager), incl. 'down' stacks
  $composeUncertain = array();
  $composeRootBound = array();
  $composeProtected = appdataCleanupNgComposeReferencedPaths($composeUncertain,$composeRootBound);
  if ( ! empty($composeProtected) ) {
    $composeSet = array_flip($composeProtected);
    foreach ( $availableVolumes as $key => $volume ) {
      foreach ( appdataCleanupNgPathViews($volume['HostDir']) as $name ) {
        if ( appdataCleanupNgCoveredBy($name,$composeSet) ) unset($availableVolumes[$key]);
      }
    }
  }

  foreach ( $availableVolumes as $key => $volume ) {
    if ( ! appdataCleanupNgPathWithinAppdata($volume['HostDir']) ) {
      unset($availableVolumes[$key]);
    }
  }

  foreach ( $availableVolumes as $key => $volume ) {
    if ( appdataCleanupNgIsIgnored($volume['HostDir']) ) unset($availableVolumes[$key]);
  }

  # opt-in: filesystem scan for template-less folders not covered by any template, container, or compose stack
  $fsOrphans = array();
  $fsScanSkipped = "";
  if ( getPost("fsscan","no") === "yes" ) {
    if ( $composeUncertain ) {
      $fsScanSkipped = appdataCleanupNgExplain("","A Docker Compose stack can't be fully read, so the scan can't tell which folders are in use","Fix or remove the stack in Compose Manager",$composeUncertain);
    } else {
      $coveredSegs = $templateSegs;
      foreach ( $inUse as $u => $unused ) { $s = appdataCleanupNgOwnerSegment($u); if ( $s !== "" ) $coveredSegs[$s] = true; }
      foreach ( $composeProtected as $p ) { $s = appdataCleanupNgOwnerSegment($p); if ( $s !== "" ) $coveredSegs[$s] = true; }
      $fsOrphans = appdataCleanupNgFilesystemOrphans($coveredSegs);
      foreach ( $fsOrphans as $key => $volume ) {
        if ( appdataCleanupNgIsIgnored($volume['HostDir']) || ! appdataCleanupNgPathWithinAppdata($volume['HostDir']) ) unset($fsOrphans[$key]);
      }
    }
    if ( $fsScanSkipped !== "" ) appdataCleanupNgLog("fsscan skipped (fail closed): ".$fsScanSkipped,LOG_WARNING);
  }

  # log one line per scan so "nothing showed up" is diagnosable without UI noise
  appdataCleanupNgLog(sprintf("scan - templates=%d, docker_containers=%d, compose_protected=%d, offered=%d, fs_offered=%d%s",
    count($all_files), count($containers), count($composeProtected), count($availableVolumes), count($fsOrphans),
    is_dir("/var/lib/docker/tmp") ? "" : " [docker service not running]"));

  $renderRow = function($volume,$noTemplate=false) {
    $sizeLabel = appdataCleanupNgFormatBytes(appdataCleanupNgFolderSizeBytes($volume['HostDir']));
    $zfs = appdataCleanupNgResolveZfsDataset($volume['HostDir']);
    $badges = "";
    if ( $zfs !== "" ) $badges .= "<span class='acng-zfs' title='ZFS dataset: ".htmlspecialchars($zfs,ENT_QUOTES)."'>ZFS</span>";
    if ( $noTemplate ) $badges .= "<span class='acng-notpl' title='No saved template references this folder'>no template</span>";
    $h = htmlspecialchars($volume['HostDir'],ENT_QUOTES);
    $zfsAttr = $zfs !== "" ? " data-zfs='1'" : "";
    return "<div class='acng-row'>"
         . "<label class='acng-rowmain'>"
         . "<input type='checkbox' class='appdata' value='".$h."'".$zfsAttr.">"
         . "<span class='acng-app'>".htmlspecialchars($volume['Name']).$badges."</span>"
         . "<span class='acng-path'>".htmlspecialchars($volume['HostDir'])."</span>"
         . "<span class='acng-size'>".htmlspecialchars($sizeLabel)."</span>"
         . "</label>"
         # the path a delete acts on: a folder on the cache pool goes through /mnt/user
         . "<a href='#' class='acng-browse' data-path='".appdataCleanupNgUrlPath(str_replace("/mnt/cache/","/mnt/user/",$volume['HostDir']))."' aria-expanded='false' onclick='browseThis(this);return false;' title='Show what is in this folder'>browse</a>"
         . "<span class='acng-ignore' data-path='".$h."' onclick='ignoreThis(this)' title='Never offer this folder'>ignore</span>"
         . "</div>";
  };

  if ( $fsScanSkipped !== "" ) {
    echo "<div class='acng-empty'>&#9888; ".nl2br(htmlspecialchars($fsScanSkipped))."</div>";
  }
  if ( empty($availableVolumes) && empty($fsOrphans) ) {
    echo "<div class='acng-empty'>No orphaned appdata folders found.</div>";
  } else {
    echo "<div class='acng-list'>";
    # what can reach a whole appdata root is named here: whether it uses one of the folders can't be told
    $stacks = array_map(function($name) { return $name." (Compose stack)"; },$composeRootBound);
    $rootMounters = array_merge(appdataCleanupNgRootMounters($users),$stacks);
    if ( $rootMounters ) echo "<div class='acng-section'>&#9888; ".htmlspecialchars(implode(", ",$rootMounters),ENT_QUOTES|ENT_SUBSTITUTE)." can reach appdata folders through a whole-share mount. Check that none of these folders is theirs.</div>";
    foreach ($availableVolumes as $volume) echo $renderRow($volume);
    if ( ! empty($fsOrphans) ) {
      echo "<div class='acng-section'>&#9888; No saved template &mdash; found by filesystem scan. Verify carefully before deleting.</div>";
      foreach ($fsOrphans as $volume) echo $renderRow($volume,true);
    }
    echo "</div>";
  }

  $ignored = array_keys(appdataCleanupNgIgnoreList());
  if ( ! empty($ignored) ) {
    echo "<div class='acng-ignored'><div class='acng-sub'>Ignored (never offered):</div>";
    foreach ($ignored as $ip) {
      $h = htmlspecialchars($ip,ENT_QUOTES);
      echo "<div class='acng-irow'><span class='acng-ipath'>".htmlspecialchars($ip)."</span>"
         . "<span class='acng-unignore' data-path='".$h."' onclick='unignoreThis(this)'>remove</span></div>";
    }
    echo "</div>";
  }

  # opt-in: stale templates (saved templates with no installed container)
  if ( getPost("stale","no") === "yes" ) {
    $stale = appdataCleanupNgStaleTemplates(array_keys($containers));
    if ( empty($stale) ) {
      echo "<div class='acng-templates'><div class='acng-sub'>Stale templates: none (every saved template has an installed container).</div></div>";
    } else {
      echo "<div class='acng-templates'><div class='acng-sub'>&#9888; Stale templates (no installed container) &mdash; deleting removes the saved container config only:</div>";
      foreach ( $stale as $t ) {
        $exists = $t['appdata'] !== "" && is_dir(str_replace("/mnt/cache/","/mnt/user/",$t['appdata']));
        $h = htmlspecialchars($t['file'],ENT_QUOTES);
        echo "<div class='acng-irow'><label class='acng-rowmain'>"
           . "<input type='checkbox' class='staletpl' value='".$h."'>"
           . "<span class='acng-tname'>".htmlspecialchars($t['name'])."</span>"
           . "<span class='acng-ipath'>".htmlspecialchars(basename($t['file'])).($exists ? " &middot; appdata still present" : "")."</span>"
           . "</label></div>";
      }
      echo "<div class='acng-toolbar' style='margin-top:10px'>"
         . "<input type='button' onclick='toggleSelectAllTemplates(this);' value='Select All' id='selectAllTpl'>"
         . "<input type='button' class='acng-tpl-delete' onclick='deleteSelectedTemplates();' value='Delete Selected Templates'>"
         . "</div>";
      echo "</div>";
    }
  }
  break;

case "deleteAppdata":
  # array param avoids the old "*"-separator collision (a folder whose name contains "*" split into two real siblings)
  $paths = ( isset($_POST['paths']) && is_array($_POST['paths']) ) ? $_POST['paths'] : explode("*",(string)getPost("paths",""));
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
  $inUseNow = appdataCleanupNgInUse($users);
  $composeNow = array();
  $composeUncertainDel = array();
  foreach ( appdataCleanupNgComposeReferencedPaths($composeUncertainDel) as $cp ) $composeNow[$cp] = true;
  # fail closed: a stack that can't be fully read (see appdataCleanupNgComposeReferencedPaths) means the
  # protected set is incomplete, so we cannot prove a stopped stack is not being deleted
  if ( $composeUncertainDel ) {
    appdataCleanupNgLog("deleteAppdata refused: compose protection incomplete (".implode("; ",$composeUncertainDel).")",LOG_WARNING);
    echo appdataCleanupNgExplain("","A Docker Compose stack can't be fully read, so a stopped stack can't be ruled out","Fix or remove the stack in Compose Manager, then try again",$composeUncertainDel);
    break;
  }
  $refused = array();
  $partly = 0;   # folders rm got partway through: they are listed, but not counted as untouched
  foreach ($paths as $path) {
    $path = (string)$path;
    if ( $path === "" ) { $refused[] = appdataCleanupNgExplain("(empty path)","The page sent an empty path","Reload the page and try again"); continue; }
    # a forged value must never reach syslog or the reply verbatim
    if ( appdataCleanupNgHasControlChars($path) ) { $refused[] = appdataCleanupNgExplain("(invalid path)","The page sent a path with control characters","Reload the page and try again"); continue; }
    if ( ! appdataCleanupNgPathWithinAppdata($path) ) {
      $refused[] = appdataCleanupNgExplain($path,"Outside the appdata share, so this plugin won't delete it","Delete it yourself if you're sure nothing needs it");
      continue;
    }
    # resolve symlinks BEFORE any protection check: a link inside appdata would otherwise pass the checks
    # under its own name while rm/zfs acts on its target, so every guard below runs on $real
    $real = @realpath(str_replace("/mnt/cache/","/mnt/user/",$path));
    if ( $real === false ) {
      $refused[] = appdataCleanupNgExplain($path,"Already gone","Reload the page");
      continue;
    }
    if ( ! appdataCleanupNgPathWithinAppdata($real) ) {
      $refused[] = appdataCleanupNgExplain($path,"A link to a folder outside the appdata share, so this plugin won't delete it","Delete the link yourself if you're sure nothing needs it");
      continue;
    }
    # what uses it may name the link or its target, so both names are checked
    $names = array_unique(array_merge(appdataCleanupNgPathViews($path),appdataCleanupNgPathViews($real)));
    $claimed = false;
    foreach ( $names as $c ) if ( appdataCleanupNgCoveredBy($c,$composeNow) ) $claimed = true;
    $user = appdataCleanupNgUsedBy($names,$inUseNow);
    if ( $claimed ) { $refused[] = appdataCleanupNgExplain($path,"Used by a Compose stack","Remove the stack, or its mapping, in Compose Manager first"); continue; }
    if ( $user )    { $refused[] = appdataCleanupNgExplain($path,$user['problem'],$user['next']); continue; }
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
    exec("rm -rf ".escapeshellarg($real)." 2>&1",$rmOut,$rmRc);
    if ( $rmRc !== 0 || @file_exists($real) ) {
      # rm names the blocker (busy, permission); one clean line, since it can echo hostile file names
      $partly++;
      $refused[] = appdataCleanupNgExplain($path,"Not fully deleted","A file may be in use or read-only. Check the System Log, then try again",array_slice($rmOut,0,3));
    }
  }
  if ( ! empty($refused) ) {
    appdataCleanupNgLog("refused/failed delete: ".implode(", ",$refused),LOG_WARNING);
    echo "refused ".(count($refused)-$partly)." of ".count($paths).":\n".implode("\n\n",$refused);
    break;
  }
  echo "deleted";
  break;

case "peekFile":
  $peek = appdataCleanupNgPeek(rawurldecode((string)($_POST['path'] ?? "")));
  if ( $peek === null ) { echo "<div class='acng-peekinfo'>This file can't be shown.</div>"; break; }
  echo "<div class='acng-peekinfo'><span>".str_replace(" - ","</span> - <span>",htmlspecialchars($peek['info']))."</span></div>";   # a narrow screen wraps between the facts, not inside the date
  # ENT_SUBSTITUTE: text cut mid-character or not UTF-8 must not come out blank; the newline after <pre> is one HTML drops
  if ( $peek['text'] !== null ) echo "<pre>\n".htmlspecialchars($peek['text'],ENT_QUOTES|ENT_SUBSTITUTE)."</pre>";
  break;

case "captureDiagnostics":
  echo appdataCleanupNgBuildDiagnostics();
  break;

case "ignorePath":
  echo appdataCleanupNgAddIgnore(getPost("path","")) ? "ok" : "failed";
  break;

case "unignorePath":
  echo appdataCleanupNgRemoveIgnore(getPost("path","")) ? "ok" : "failed";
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
