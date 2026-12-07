<?php
declare(strict_types=1);
namespace Customs\Documents;

use Customs\Http\ApiError;

/** Upload groups by document kind were replaced by automatic intake (Intake); only the active-work guard is left. */
final class UploadGroups
{
    public static function requireMutable(array $state):void
    {
        foreach($state['jobs']??[] as $job)if(in_array($job['kind'],['ocr','mapping'],true)&&in_array($job['status'],['queued','running'],true))throw new ApiError('EXTRACTION_ACTIVE','Дождитесь завершения распознавания и заполнения граф, прежде чем менять вложения.',409);
    }
}
