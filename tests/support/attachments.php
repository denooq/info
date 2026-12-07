<?php
declare(strict_types=1);

function attachmentFixture():array
{
    $config=new Customs\Config(['runtime_dir'=>sys_get_temp_dir().'/customs-delete-'.bin2hex(random_bytes(8))]);
    $store=new Customs\Storage\SessionStore($config);$uploads=new Customs\Documents\Uploads($config,$store);$s=$store->create()['state'];
    foreach(['04021','04021','02015'] as $i=>$kind)$s=$uploads->addFromPath($s['id'],dirname(__DIR__,2).'/reference/source-documents/example2/авиа.pdf','sample'.$i.'.pdf',$s['dataRevision'],false,$kind);
    return [$config,$store,$uploads,$s,array_keys($s['documents'])];
}
