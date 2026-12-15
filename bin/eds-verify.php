<?php
declare(strict_types=1);

/*
 * Verifies a detached CMS signature with the NUC KalkanCrypt C library through FFI and prints the signer's subject.
 * Started only by Customs\Auth\KalkanEdsVerifier in its own process (php -n -d extension=ffi -d ffi.enable=1):
 * FFI stays off in the web PHP, and a crash of the native library cannot take the web worker down.
 *
 *   php bin/eds-verify.php <library dir> <library file> <CA dir> [--probe]  < {"data": "<base64>", "cms": "<base64>"}
 *
 * Output: {"ok":true,"subject":{...}} or {"ok":false,"reason":"SIGNATURE|VALIDITY|ISSUER|UNAVAILABLE","detail":"..."}.
 * The detail is for the server log only. Revocation (OCSP/CRL) is not checked by decision of the project.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

const KC_CERT_CA = 0x201;
const KC_CERT_INTERMEDIATE = 0x202;
const KC_SIGN_CMS = 0x2;
const KC_IN_BASE64 = 0x10;
const KC_IN2_BASE64 = 0x20;
const KC_DETACHED_DATA = 0x40;
const KC_OUT_PEM = 0x200;
const BUFFER = 131072;
/** Certificate properties of X509CertificateGetInfo. */
const PROPERTIES = ['iin' => 0x80d, 'bin' => 0x810, 'commonName' => 0x80a, 'givenName' => 0x80b, 'organization' => 0x80f, 'extendedKeyUsage' => 0x816];
/** KalkanCrypt result codes (KalkanCrypt.h, KCR_BASE 0x08F00000) grouped by what the user is told. */
const REASONS = [
    'VALIDITY' => [0x0a, 0x0b],
    'ISSUER' => [0x0c, 0x0e, 0x20, 0x40],
    'SIGNATURE' => [0x1c, 0x1d, 0x1e, 0x23, 0x24, 0x25, 0x32, 0x39, 0x3a, 0x3d],
];

function answer(array $result): never
{
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    exit(0);
}

function refuse(string $reason, string $detail): never { answer(['ok' => false, 'reason' => $reason, 'detail' => $detail]); }

/** For VerifyData: KalkanCrypt codes by group; codes of the underlying crypto engine (outside KCR_BASE) reject the signature. */
function reasonFor(int $code, string $detail): string
{
    // KCR_CERTTIMEINVALID also covers a chain without a trusted NUC root; only the text tells them apart.
    if ($code === 0x08F00042) return preg_match('/expired|not yet valid/i', $detail) ? 'VALIDITY' : 'ISSUER';
    foreach (REASONS as $reason => $codes) if (in_array($code - 0x08F00000, $codes, true)) return $reason;
    return ($code & 0xFFF00000) === 0x08F00000 ? 'UNAVAILABLE' : 'SIGNATURE';
}

[$libraryDir, $library, $caDir] = [$argv[1] ?? '', $argv[2] ?? '', $argv[3] ?? ''];
if (!extension_loaded('ffi')) refuse('UNAVAILABLE', 'FFI extension is not loaded');
if (!is_dir($libraryDir) || !is_file("$libraryDir/$library") || !is_dir($caDir)) refuse('UNAVAILABLE', 'library or CA directory not found');
try {
    // The PC/SC library must stay loaded for the lifetime of KalkanCrypt: keep the reference.
    $pcsc = is_file("$libraryDir/libpcsclite.so.1") ? FFI::cdef('', "$libraryDir/libpcsclite.so.1") : null;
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
  unsigned long (*SignXML)(char *, int, char *, int, unsigned char *, int *, char *, char *, char *);
  unsigned long (*VerifyData)(char *, int, char *, int, unsigned char *, int, char *, int *, char *, int *, int, char *, int *);
  unsigned long (*VerifyXML)(char *, int, char *, int, char *, int *);
  unsigned long (*KC_getCertFromXML)(const char *, int, int, char *, int *);
  unsigned long (*KC_getSigAlgFromXML)(const char *, int, char *, int *);
  unsigned long (*KC_GetLastError)(void);
  unsigned long (*KC_GetLastErrorString)(char *, int *);
  void (*KC_XMLFinalize)(void);
  void (*KC_Finalize)(void);
  void (*KC_TSASetUrl)(char *);
  unsigned long (*KC_GetTimeFromSig)(char *, int, int, int, time_t *);
  unsigned long (*KC_SetProxy)(int, char *, char *, char *, char *);
  unsigned long (*KC_GetCertFromCMS)(char *, int, int, int, char *, int *);
} stKCFunctionsType;
int KC_GetFunctionList(stKCFunctionsType **KCfunc);
C, "$libraryDir/$library");
} catch (Throwable $error) {
    refuse('UNAVAILABLE', 'library load failed: ' . $error->getMessage());
}

/** A zero-terminated buffer of at least $size bytes holding $value; large buffers keep the library inside them. */
$buffer = static function (string $value, int $size = BUFFER) use ($kc): FFI\CData {
    $size = max($size, strlen($value) + 1);
    $cdata = $kc->new("char[$size]", false);
    FFI::memset($cdata, 0, $size);
    if ($value !== '') FFI::memcpy($cdata, $value, strlen($value));
    return $cdata;
};
$pointer = static fn(FFI\CData $array, string $type = 'char*'): FFI\CData => $kc->cast($type, FFI::addr($array[0]));
$length = static function (int $value) use ($kc): FFI\CData { $cdata = $kc->new('int'); $cdata->cdata = $value; return $cdata; };

$list = $kc->new('stKCFunctionsType*');
$kc->KC_GetFunctionList(FFI::addr($list));
$f = $list[0];
$failure = static function (int $code) use ($f, $buffer, $length): string {
    $text = $buffer('', 4096); $size = $length(4096);
    ($f->KC_GetLastErrorString)($text, FFI::addr($size));
    return sprintf('0x%08X %s', $code, trim(FFI::string($text, max(0, min($size->cdata, 400)))));
};

$code = ($f->KC_Init)();
if ($code !== 0) refuse('UNAVAILABLE', 'KC_Init ' . $failure($code));
$roots = glob(rtrim($caDir, '/') . '/*.pem') ?: [];
if ($roots === []) refuse('UNAVAILABLE', 'no CA certificates');
// Roots first, then intermediate NUC certificates.
usort($roots, fn(string $a, string $b): int => (str_contains(basename($b), 'root') <=> str_contains(basename($a), 'root')) ?: strcmp($a, $b));
foreach ($roots as $path) {
    $code = ($f->X509LoadCertificateFromFile)($buffer($path, strlen($path) + 1), str_contains(basename($path), 'root') ? KC_CERT_CA : KC_CERT_INTERMEDIATE);
    if ($code !== 0) refuse('UNAVAILABLE', 'CA ' . basename($path) . ' ' . $failure($code));
}

// bin/check-platform.php: the library loads, initializes and accepts the NUC roots; nothing is verified.
if (($argv[4] ?? '') === '--probe') answer(['ok' => true, 'probe' => count($roots)]);

$input = json_decode((string) stream_get_contents(STDIN, 65536), true);
$base64 = '/^[A-Za-z0-9+\/]+={0,2}$/D';
if (!is_array($input) || !is_string($input['data'] ?? null) || !is_string($input['cms'] ?? null)
    || !preg_match($base64, $input['data']) || !preg_match($base64, preg_replace('/\s+/', '', $input['cms']) ?? '')) {
    refuse('SIGNATURE', 'request is not base64');
}
$data = $input['data'];
$cms = preg_replace('/\s+/', '', $input['cms']);
if (strlen($cms) > BUFFER - 1) refuse('SIGNATURE', 'signature is too large');

$dataBuffer = $buffer($data);
$cmsBuffer = $buffer($cms);
$outData = $buffer(''); $outDataLength = $length(BUFFER);
$outInfo = $buffer(''); $outInfoLength = $length(BUFFER);
$outCert = $buffer(''); $outCertLength = $length(BUFFER);
$code = ($f->VerifyData)($buffer(''), KC_SIGN_CMS | KC_IN_BASE64 | KC_IN2_BASE64 | KC_DETACHED_DATA,
    $pointer($dataBuffer), strlen($data), $pointer($cmsBuffer, 'unsigned char*'), strlen($cms),
    $outData, FFI::addr($outDataLength), $outInfo, FFI::addr($outInfoLength), 0, $outCert, FFI::addr($outCertLength));
if ($code !== 0) { $detail = $failure($code); refuse(reasonFor($code, $detail), 'VerifyData ' . $detail); }

$certificate = $buffer(''); $certificateLength = $length(BUFFER);
$code = ($f->KC_GetCertFromCMS)($pointer($cmsBuffer), strlen($cms), 1, KC_SIGN_CMS | KC_IN_BASE64 | KC_OUT_PEM, $certificate, FFI::addr($certificateLength));
if ($code !== 0) refuse('UNAVAILABLE', 'KC_GetCertFromCMS ' . $failure($code));
$pem = FFI::string($certificate, max(0, min($certificateLength->cdata, BUFFER)));
$pemBuffer = $buffer($pem);

$subject = [];
foreach (PROPERTIES as $name => $property) {
    $value = $buffer('', 65536); $valueLength = $length(65536);
    $code = ($f->X509CertificateGetInfo)($pointer($pemBuffer), strlen($pem), $property, $pointer($value, 'unsigned char*'), FFI::addr($valueLength));
    // A missing property (an individual has no BIN, an information system no IIN) is not an error here.
    $subject[$name] = $code === 0 ? trim(FFI::string($value, max(0, min($valueLength->cdata, 65536)))) : null;
}
preg_match_all('/\d+(?:\.\d+)+/', (string) $subject['extendedKeyUsage'], $oids);
$subject['extendedKeyUsage'] = array_values(array_unique($oids[0]));
foreach (['commonName' => 'CN', 'givenName' => 'G', 'organization' => 'O'] as $name => $prefix) {
    if (is_string($subject[$name]) && stripos($subject[$name], $prefix . '=') === 0) $subject[$name] = trim(substr($subject[$name], strlen($prefix) + 1));
}
($f->KC_Finalize)();
answer(['ok' => true, 'subject' => $subject]);
