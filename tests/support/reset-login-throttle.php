<?php
// Browser tests: the login test enters a wrong password on purpose; repeated runs from 127.0.0.1 must not lock the local login.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/src/bootstrap.php';
$dir=Customs\Auth\Storage::directory(Customs\Config::load(),'throttle');
foreach(glob($dir.'/*.json')?:[] as $path)if(!is_link($path))unlink($path);
