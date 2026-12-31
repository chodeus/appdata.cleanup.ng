#!/usr/bin/env php
<?php
// zfs for stale-and-size.test.php. Its datasets are in /tmp/acng-pool/zfs.json, what is mounted in proc/*/mountinfo beside it, and an unmounted dataset's
// files in a folder there. As OpenZFS 2.4.5 did, destroy -r takes the snapshots and unmounts before it finds that a container still has a dataset
$root = "/tmp/acng-pool";
$pool = json_decode(file_get_contents("$root/zfs.json"), true);
$name = end($argv);
$inside = preg_grep("~^" . preg_quote($name, "~") . "([/@]|$)~", array_keys($pool));
$end = function($said = "") use (&$pool, $root) { file_put_contents("$root/zfs.json", json_encode($pool)); echo $said; exit($said === "" ? 0 : 1); };
$option = function($flag) use ($argv) { return explode(",", $argv[array_search($flag, $argv, true) + 1]); };
$kernel = function($text) { return str_replace(" ", "\\040", $text); };   // as mountinfo has it
$unmount = function($name) use (&$unmount, &$pool, $root, $kernel) {   // what is mounted in it goes first, and its snapshots' views with it. Returns what it says when it can't
  if ( ( $pool[$name]["mounted"] ?? "-" ) !== "yes" ) return "cannot unmount '$name': not currently mounted\n";
  $at = $pool[$name]["mountpoint"];
  foreach ( $pool as $each => $set ) {
    $said = $set["mounted"] === "yes" && strpos($set["mountpoint"], "$at/") === 0 ? $unmount($each) : "";
    if ( $said !== "" ) return $said;
  }
  if ( isset($pool[$name]["open"]) ) return "cannot unmount '$at': pool or dataset is busy\n";
  foreach ( array_merge(array("$root/proc/self"), array_map("dirname", glob("$root/proc/*/follows"))) as $view ) {
    file_put_contents("$view/mountinfo", preg_replace("~.* - zfs " . preg_quote($kernel($name), "~") . "(@\S+)? r[ow]\n~", "", file_get_contents("$view/mountinfo")));
  }
  rename($at, "$root/" . md5($name)); mkdir($at);
  if ( isset($pool[$name]["under"]) ) touch("$at/under");   // a file from before it was mounted
  $pool[$name]["mounted"] = "no";
  return "";
};

switch ( $argv[1] ) {
case "list":
  $all = ! in_array("-r", $argv);
  if ( ! $all && ! $inside ) exit(1);
  foreach ( $all ? array_keys($pool) : $inside as $each ) {
    if ( array_intersect(array("all", $pool[$each]["type"]), $option("-t")) ) echo implode("\t", array_map(function($column) use ($pool, $each) { return $column === "name" ? $each : $pool[$each][$column]; }, $option("-o"))), "\n";
  }
  exit(isset($pool[$name]["unreadable"]) || isset($pool[$name]["suspended"]) ? 1 : 0);
case "unmount":
  $end($unmount($name));
case "mount":
  if ( isset($pool[$name]["canmount"]) && $pool[$name]["mounted"] === "no" ) $end("cannot mount '$name': 'canmount' property is set to 'off'\n");
  if ( isset($pool[$name]["suspended"]) ) $end("cannot open '$name': pool I/O is currently suspended\n");
  $at = $pool[$name]["at"] ?? $pool[$name]["mountpoint"];
  @unlink("$at/under"); @rmdir($at); rename("$root/" . md5($name), $at);
  file_put_contents("$root/proc/self/mountinfo", "50 36 0:50 / " . $kernel($at) . " rw shared:9 - zfs " . $kernel($name) . " rw\n", FILE_APPEND);
  $pool[$name]["mounted"] = "yes";
  $end();
case "destroy":
  if ( count($inside) > 1 && ! in_array("-r", $argv) ) $end("cannot destroy '$name': filesystem has children\nuse '-r' to destroy the following datasets:\n");
  $clones = array_diff(array_column(array_intersect_key($pool, array_flip($inside)), "clones"), $inside, array("-"));
  if ( $clones ) $end("cannot destroy '$name': filesystem has dependent clones\nuse '-R' to destroy the following datasets:\n" . implode("\n", $clones) . "\n");
  if ( isset($pool[$name]["suspends"]) ) {
    foreach ( $inside as $each ) $pool[$each]["suspended"] = true;
    $end("cannot open '$name': pool I/O is currently suspended\n");
  }
  $said = "";
  foreach ( preg_grep("/@/", $inside) as $each ) {
    if ( isset($pool[$each]["sent"]) || $pool[$each]["userrefs"] ) $said .= "cannot destroy snapshot $each: dataset is busy\n";
    else unset($pool[$each]);
  }
  $sets = preg_grep("/@/", $inside, PREG_GREP_INVERT);
  rsort($sets);   // the inner ones first
  foreach ( $sets as $each ) {
    if ( count(preg_grep("~^" . preg_quote($each, "~") . "[/@]~", array_keys($pool))) ) continue;   // something in it stays
    $busy = $pool[$each]["mounted"] === "yes" ? $unmount($each) : "";
    if ( $busy === "" && preg_grep("~ - zfs " . preg_quote($kernel($each), "~") . " rw$~", array_merge(...array_map("file", glob("$root/proc/[0-9]*/mountinfo")))) ) $busy = "cannot destroy '$each': dataset is busy\n";
    $said .= $busy;
    if ( $busy !== "" ) continue;
    if ( ! isset($pool[$each]["own"]) ) @rmdir($pool[$each]["mountpoint"]);   // zfs leaves the folder of a mountpoint that isn't inherited
    unset($pool[$each]);
  }
  $end($said);
}
exit(2);
