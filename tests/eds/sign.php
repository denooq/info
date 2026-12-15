<?php
declare(strict_types=1);

// Test helper: the detached CMS signature NCALayer would make, from a key file of the SDK.
//   php-kalkan -d ffi.enable=1 sign.php <library dir> <p12> <password> <base64 data>
const KCST_PKCS12 = 0x1;
const KC_SIGN_CMS = 0x2;
const KC_IN_BASE64 = 0x10;
const KC_DETACHED_DATA = 0x40;
const KC_WITH_CERT = 0x80;
const KC_OUT_BASE64 = 0x800;
const BUFFER = 131072;

[, $dir, $p12, $password, $data] = $argv;
$kc = FFI::cdef(<<<'C'
typedef long time_t;
typedef struct stKCFunctions {
  unsigned long (*KC_Init)(void);
  unsigned long (*KC_GetTokens)(unsigned long, char *, unsigned long *);
  unsigned long (*KC_GetCertificatesList)(char *, unsigned long *);
  unsigned long (*KC_LoadKeyStore)(int, char *, int, char *, int, char *);
  unsigned long (*X509LoadCertificateFromFile)(char *, int);
  unsigned long (*X509LoadCertificateFromBuffer)(unsigned char *, int, int);
  unsigned long (*X509ExportCertificateFromStore)(char *, int, char *, int *);
  unsigned long (*X509CertificateGetInfo)(char *, int, int, unsigned char *, int *);
  unsigned long (*X509ValidateCertificate)(char *, int, int, char *, long long, char *, int *, int, char *, int *);
  unsigned long (*HashData)(char *, int, char *, int, unsigned char *, int *);
  unsigned long (*SignHash)(char *, int, char *, int, unsigned char *, int *);
  unsigned long (*SignData)(char *, int, char *, int, unsigned char *, int, unsigned char *, int *);
} stKCFunctionsType;
int KC_GetFunctionList(stKCFunctionsType **KCfunc);
C, "$dir/libkalkancryptwr-64.so.2.0.12");
$list = $kc->new('stKCFunctionsType*');
$kc->KC_GetFunctionList(FFI::addr($list));
$f = $list[0];
$buffer = static function (string $value) use ($kc): FFI\CData {
    $cdata = $kc->new('char[' . BUFFER . ']', false);
    FFI::memset($cdata, 0, BUFFER);
    if ($value !== '') FFI::memcpy($cdata, $value, strlen($value));
    return $cdata;
};
if (($code = ($f->KC_Init)()) !== 0) { fwrite(STDERR, sprintf("KC_Init 0x%X\n", $code)); exit(1); }
$code = ($f->KC_LoadKeyStore)(KCST_PKCS12, $buffer($password), strlen($password), $buffer($p12), strlen($p12), $buffer(''));
if ($code !== 0) { fwrite(STDERR, sprintf("KC_LoadKeyStore 0x%X\n", $code)); exit(1); }
$in = $buffer($data);
$out = $buffer('');
$length = $kc->new('int'); $length->cdata = BUFFER;
$code = ($f->SignData)($buffer(''), KC_SIGN_CMS | KC_IN_BASE64 | KC_OUT_BASE64 | KC_DETACHED_DATA | KC_WITH_CERT,
    $kc->cast('char*', FFI::addr($in[0])), strlen($data), $kc->cast('unsigned char*', FFI::addr($buffer('')[0])), BUFFER,
    $kc->cast('unsigned char*', FFI::addr($out[0])), FFI::addr($length));
if ($code !== 0) { fwrite(STDERR, sprintf("SignData 0x%X\n", $code)); exit(1); }
echo preg_replace('/\s+/', '', FFI::string($out, $length->cdata));
