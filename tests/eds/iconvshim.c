/* KalkanCrypt expects GNU libiconv symbols (alt-php on PS.kz provides them); glibc iconv stands in on the test image. */
#include <iconv.h>
iconv_t libiconv_open(const char *t, const char *f) { return iconv_open(t, f); }
size_t libiconv(iconv_t cd, char **i, size_t *il, char **o, size_t *ol) { return iconv(cd, i, il, o, ol); }
int libiconv_close(iconv_t cd) { return iconv_close(cd); }
