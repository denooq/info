<?php
declare(strict_types=1);

use Customs\Auth\FileAllowedUsers;

function allowedFile(string $content): string
{
    $path = sys_get_temp_dir() . '/customs-allowed-' . bin2hex(random_bytes(6)) . '.txt';
    file_put_contents($path, $content);
    return $path;
}

test('only an exact BIN;IIN pair of the file is allowed', function (): void {
    $users = new FileAllowedUsers(allowedFile("\u{FEFF}123456789021;123456789012\r\n\r\n  000000000001;012345678901  \n123456789021;123456789012\n"));
    truth($users->isAllowed('123456789021', '123456789012'));
    truth($users->isAllowed('000000000001', '012345678901'), 'leading zeros count');
    truth(!$users->isAllowed('123456789021', '999999999999'), 'BIN with another IIN');
    truth(!$users->isAllowed('123456789012', '123456789021'), 'swapped pair');
    truth(!$users->isAllowed('00000000001', '012345678901'), 'leading zero dropped');
});

test('malformed lines give nobody access and a missing file allows nobody', function (): void {
    $users = new FileAllowedUsers(allowedFile("12345678902;123456789012\n123456789021;123456789012x\n123456789021,123456789013\n# 123456789021;123456789014\n"));
    truth(!$users->isAllowed('12345678902', '123456789012'));
    truth(!$users->isAllowed('123456789021', '123456789012'));
    truth(!$users->isAllowed('123456789021', '123456789013'));
    truth(!$users->isAllowed('123456789021', '123456789014'));
    truth(!(new FileAllowedUsers(sys_get_temp_dir() . '/customs-no-such-file.txt'))->isAllowed('123456789021', '123456789012'));
});

test('the file is read on every check', function (): void {
    $path = allowedFile('');
    $users = new FileAllowedUsers($path);
    truth(!$users->isAllowed('123456789021', '123456789012'));
    file_put_contents($path, "123456789021;123456789012\n");
    truth($users->isAllowed('123456789021', '123456789012'));
});
