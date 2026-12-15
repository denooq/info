<?php
// Browser tests: an administrator login in the runtime of the local server, without the login form.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/src/bootstrap.php';require __DIR__.'/fixtures.php';
echo json_encode(['authToken'=>fixtureLogin(Customs\Config::load())['token']],JSON_THROW_ON_ERROR);
