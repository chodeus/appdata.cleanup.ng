<?PHP
# The appdata folders that User Scripts and Mover Tuning's settings name. Where a script gets a folder's name from a list, an argument or
# a command, it can't be told which folder that is, so then each one counts whose name is anywhere in the script

# what a search gave; one that gave up must not pass for one that found nothing
function appdataCleanupNgSearched($result) {
  if ( $result === null || $result === false ) throw new UnexpectedValueException("search failed: ".preg_last_error());
  return $result;
}

# the $names as the $text of a script has them, written => name: one with a space, a quote ... gets a stand-in there, however it is quoted
function appdataCleanupNgWrittenNames($names,&$text) {
  $written = array();
  usort($names,function($a,$b) { return strlen($b) - strlen($a); });   # a name may have a shorter one in it
  foreach ( $names as $i => $name ) {
    $plain = str_replace(array('"',"'","\\"),"",$name);
    if ( $plain === "" ) continue;
    $written[$plain] = $name;
    if ( ! preg_match('/[^\w.-]/',$plain) ) continue;
    $letters = implode('["\'\\\\]*+',array_map("preg_quote",str_split($plain)));
    $text = appdataCleanupNgSearched(preg_replace('#'.$letters.'#',"\1".$i."\1",$text));
    $written["\1".$i."\1"] = $name;
  }
  return $written;
}

# what the variables in a script's $text stand for, name => text, as far as that can be told: $share where that is one of its values, else its
# only value, but not a number, which may be counted up, nor the only value of $1 ..., which is another in each function
function appdataCleanupNgKnownVariables($text,$share) {
  # VAR=value, VAR=(one two), VAR[key]=value, VAR+=value, also inside another value
  $value = '"[^"]*+"|\'[^\']*+\'|\$?\([^()]*+\)?+|[^\s;|&<>()"\'}]++';
  appdataCleanupNgSearched(preg_match_all('/(?=(?<![\w=])(\w++)(?:\[[^\]\n]*+\])?+\+?=((?:'.$value.'){1,99}+))/',$text,$found,PREG_SET_ORDER));
  $values = array();
  foreach ( $found as $set ) $values[$set[1]][str_replace(array('"',"'"),"",$set[2])] = true;
  $known = array("DOCKER_APP_CONFIG_PATH" => $share);
  foreach ( $values as $name => $texts ) {
    if ( preg_grep('#'.preg_quote($share,"#").'/*+(?![^\s();|&<>,:}])|DOCKER_APP_CONFIG_PATH#',array_keys($texts)) ) $known[$name] = $share;
    elseif ( count($texts) === 1 && ! is_int($name) && preg_match('#^(?!\d++$)[\w./-]++$#',key($texts)) ) $known[$name] = key($texts);
  }
  return $known;
}

# a script's $text with the other ways to write the appdata share made $share: through another pool, a ZFS dataset, from one of its folders on, a
# variable for it or in front of it
function appdataCleanupNgOneShare($text,$share) {
  $below = array_map(function($folder) { return preg_quote($folder,"#"); },array_slice(explode("/",$share),3));
  $any = array_reduce($below,function($front,$folder) { return $front === null ? $folder : "(?:".$front."/)?".$folder; });
  $ways = '/mnt/+[^/\s]+/+'.implode("/+",$below).'|(?<![\w./$}-]|\$\{)(?:(?:mnt/)?[\w.-]+/)?'.$any;
  # a variable in front of it: those that can be told are written out first
  foreach ( array("",'|(?:\$\w+|\$\{[^{}]*+\})["\']*+/?'.$any) as $unknown ) do {
    $before = $text;
    $text = appdataCleanupNgSearched(preg_replace('#(?:'.$ways.$unknown.')(?![\w.-])#',$share,$text));
    $known = appdataCleanupNgKnownVariables($text,$share);
    # in two goes: a $VAR may be in the braces of another one
    $text = appdataCleanupNgSearched(preg_replace_callback(array('#\$(\w+)#','#\$\{(\w+)([^{}]*+)\}#'),function($variable) use ($known,$share) {
      $value = $known[$variable[1]] ?? "";
      if ( $value === $share ) return $share."/";   # also for ${VAR%/}, and a name may follow at once
      return $value !== "" && empty($variable[2]) ? $value : $variable[0];
    },$text));
  } while ( $text !== $before );
  return $text;
}

# the paths below the $share in a script's $text, as far as they are written out; an @ starts the name of a snapshot
function appdataCleanupNgPathsBelow($text,$share) {
  $share = preg_quote($share,"#");
  # what is in quotes may be a path with spaces or a whole command: read both ways
  appdataCleanupNgSearched(preg_match_all('#(["\'])'.$share.'\K(?:/+(?:[^"\'/\\\\\n$`*?:{}%]++|(?!\1)["\'])++(?![$*?{%]))+#',$text,$quoted));
  $text = appdataCleanupNgSearched(preg_replace('/\\\\?"|(?<!\\\\)\'/',"",$text));
  appdataCleanupNgSearched(preg_match_all('#'.$share.'\K(?:/+(?:\\\\\W|[^\s\\\\/;|&<>(){}\[\]$`*?,:@%=\#]++)++(?![$*?{[%]))+#',$text,$bare));
  return array_merge($quoted[0],preg_replace('/\\\\(.)/','$1',$bare[0]));
}

# whether a script's $text has a tar -C to the $whole share that takes only some of it: behind it, without the options and -f's file, are
# names and no . or *
function appdataCleanupNgTarTakesSome($text,$whole) {
  $word = '(?:\$\([^()]*+\)|[^\s;|&<>()])++(?![<>])';
  appdataCleanupNgSearched(preg_match_all('#\s(?:-\w*C|--directory)\s*+\S*?'.$whole.'((?:\h++(?!-C)'.$word.')++)#',$text,$tars));
  foreach ( $tars[1] as $words ) {
    $taken = appdataCleanupNgSearched(preg_replace('#\h++-(?:\w*f\h++)?+(?:'.$word.')?+#',"",$words));
    if ( $taken !== "" && ! preg_match('#\h(?:\./?|\*)(?!\S)#',$taken) ) return true;
  }
  return false;
}

# whether a script's $text, which names the $share, may name folders without it in front: after a cd to it or a tar -C, in a container that
# gets it, in a ${list[@]/#/...}, in a list that rsync reads, in a variable that stands for the share too
function appdataCleanupNgNamesApart($text,$share) {
  if ( preg_match('/^#!(?!.*sh\b)/',$text) ) return true;   # Python, PHP ... join their paths in other ways
  $share = preg_quote($share,"#");
  $whole = $share.'/*+(?![^\s();|&<>,:}])';
  $apart = array('\b(?:cd|pushd)\s[^\n;|&]*?'.$whole,$whole.':/','--mount[\s=]++\S*?'.$whole,'/\#/[^\s}]*?'.$whole,
    '(?:^|\n)(?=[^\n]*--(?:files|include)-from)[^\n]*?'.$whole,$share.'/*'.$share);
  $text = appdataCleanupNgSearched(preg_replace('/\\\\?["\']/',"",$text));
  return appdataCleanupNgSearched(preg_match('#'.implode("|",$apart).'#',$text)) || appdataCleanupNgTarTakesSome($text,$whole);
}

# the paths in the appdata share that the $text of a script or a settings file names; $names: the folders right in the share
function appdataCleanupNgNamedPaths($text,$names) {
  $root = appdataCleanupNgAppdataRoots()[0];
  $text = $root."\n".str_replace(array("\r","\0","\\\n","\\/","/./"),array("","","","/","/"),$text);
  $written = appdataCleanupNgWrittenNames(array_merge($names,explode("/",$root)),$text);   # the share's own name may have a space too
  # a single way to write what a command gives, a default, a loop, and where something comes in later
  $forms = array('/`([^`]*+)`/' => '$($1)','/\$\{(\w+):?[-=]/' => '${$1=','/\bfor[ \t]+(\w+)[ \t]+in[ \t]+([^;\n]*+)/' => '$1=($2)', '/%s/' => "%");
  list($share,$text) = explode("\n",appdataCleanupNgSearched(preg_replace(array_keys($forms),$forms,$text)),2);
  $text = appdataCleanupNgOneShare($text,$share);
  $pattern = preg_quote($share,"#");
  if ( ! appdataCleanupNgSearched(preg_match('#'.$pattern.'(?![\w.-])#',$text)) ) return array();
  # what rsync and rclone take along is below the share
  $text = appdataCleanupNgSearched(preg_replace('#(?:--include["\']?[= ]++|(?<=["\'\s])\+ (?=[\w\1.-]*+/))(?!["\']?'.$pattern.')#',$share."/",$text));
  $found = appdataCleanupNgPathsBelow($text,$share);
  $folders = array_keys($written);
  $anywhere = appdataCleanupNgNamesApart($text,$share);
  # a name with a variable, a list or a wildcard in it: each folder that fits the rest of it
  $bare = appdataCleanupNgSearched(preg_replace('/["\']|\\\\(?=\W)/',"",$text));
  appdataCleanupNgSearched(preg_match_all('#'.$pattern.'/+\K(?:\$?\{[^{}]*+\}?+|\[[^\]\s]*+\]|[^\s\\\\/;|&<>()`:,={}\[\]@]++)++#',$bare,$parts));
  foreach ( preg_grep('/[$*?{[%]/',array_unique($parts[0])) as $part ) {
    $glob = preg_replace('/\$?\{[^{}]*+\}?+|\$\w*+|%/',"*",$part);
    # $name, {one,two} ... may be any folder; * and [a-z]* are the whole share
    if ( ! preg_match('/[a-z0-9](?![^[]*\])|\[\w+\]/i',$glob) ) $anywhere = $anywhere || $glob !== $part;
    else foreach ( $folders as $folder ) if ( fnmatch($glob,$folder) ) $found[] = "/".$folder;
  }
  if ( $anywhere ) {
    appdataCleanupNgSearched(preg_match_all('#(?<![\w.])[\w\1-]++(?:\.[\w\1-]++)*+#',str_replace(array($share,"\\n","\\t")," ",$text),$words));
    $words = array_flip(array_map("strtolower",$words[0]));
    foreach ( $folders as $folder ) if ( isset($words[strtolower($folder)]) ) $found[] = "/".$folder;
  }
  $paths = array();
  foreach ( preg_grep('#[^/.]#',array_unique($found)) as $path ) $paths[] = $root.strtr($path,$written);   # "/." is the whole share
  return $paths;
}

# the names of the folders right in the appdata share, on any pool or disk: one may be left out of the user shares
function appdataCleanupNgFolderNames() {
  $places = $roots = appdataCleanupNgAppdataRoots();
  foreach ( $roots as $root ) $places = array_merge($places,appdataCleanupNgFolderCopies($root));
  return array_column(appdataCleanupNgTopFolders($places),"Name");
}

# the appdata paths in an installed plugin's files, file => paths: those in its $folder on the flash, and one folder down, that end in $end;
# null when they can't all be read. A plugin leaves them there when it is uninstalled
function appdataCleanupNgPluginPaths($plugin,$folder,$end,$names) {
  $dir = "/boot/config/plugins/".$plugin.$folder;
  if ( ! appdataCleanupNgPluginInstalled($plugin) || ! is_dir($dir) ) return array();
  $paths = array();
  try {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS));   # throws at a folder it can't list
    $files->setMaxDepth(1);
    foreach ( $files as $file => $info ) {
      if ( $info->isDir() || substr($file,-strlen($end)) !== $end ) continue;
      $text = appdataCleanupNgReadWhole($file);
      if ( $text === false ) return null;
      $paths[$file] = appdataCleanupNgNamedPaths($text,$names);
    }
  } catch ( UnexpectedValueException $e ) {
    return null;
  }
  ksort($paths);   # the disk has them in any order
  return $paths;
}

# the User Scripts, name on their page => the appdata paths in the script; null when they can't all be read
function appdataCleanupNgUserScripts($names) {
  $files = appdataCleanupNgPluginPaths("user.scripts","/scripts","/script",$names);
  if ( $files === null ) return null;
  $scripts = array();
  foreach ( $files as $file => $paths ) {
    $name = trim((string)@file_get_contents(dirname($file)."/name"));
    if ( $name === "" ) $name = basename(dirname($file));   # one copied to the flash has no name file
    $scripts[$name] = array_merge($scripts[$name] ?? array(),$paths);
  }
  return $scripts;
}

# the appdata paths in Mover Tuning's settings, its own and those of single shares; null when they can't all be read
function appdataCleanupNgMoverTuningPaths($names) {
  $files = appdataCleanupNgPluginPaths("ca.mover.tuning","",".cfg",$names);
  return $files === null ? null : array_merge(array(),...array_values($files));
}
