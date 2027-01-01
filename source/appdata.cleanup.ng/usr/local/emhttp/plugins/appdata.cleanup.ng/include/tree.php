<?PHP
# One level of the tree browseThis() opens: jquery.filetree.js posts root and dir but no action, so exec.php can't take it.
require_once("/usr/local/emhttp/plugins/appdata.cleanup.ng/include/helpers.php");
echo "<ul class='jqueryFileTree'>".appdataCleanupNgTreeLevel(rawurldecode((string)($_POST['root'] ?? "")),rawurldecode((string)($_POST['dir'] ?? "")))."</ul>";
