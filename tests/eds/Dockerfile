# Integration test of the EDS login with the real KalkanCrypt C library (tests/eds/run.sh).
# Like PS.kz: an EL-family glibc below 2.38, PHP 8.3 with FFI in a separate process. Build context: repository root.
FROM almalinux:9
RUN dnf -y install https://rpms.remirepo.net/enterprise/remi-release-9.rpm epel-release \
 && dnf -y module enable php:remi-8.3 \
 && dnf -y install php-cli php-ffi php-mbstring libtool-ltdl pcsc-lite-libs unzip gcc \
 && dnf clean all
COPY tests/eds/iconvshim.c /tmp/iconvshim.c
RUN gcc -shared -fPIC -o /usr/lib64/libiconvshim.so /tmp/iconvshim.c \
 && printf '#!/bin/sh\nLD_PRELOAD=/usr/lib64/libiconvshim.so exec /usr/bin/php "$@"\n' > /usr/local/bin/php-kalkan \
 && chmod 755 /usr/local/bin/php-kalkan
# Signing (only the test signs) reads the system trust store: the NUC test roots go there, as the SDK install script does.
COPY resources/eds/ca/test/root_test_gost_2022.pem /etc/pki/ca-trust/source/anchors/root_test_gost_2022.crt
COPY resources/eds/ca/test/nca_gost2022_test.pem /etc/pki/ca-trust/source/anchors/nca_gost2022_test.crt
RUN update-ca-trust
WORKDIR /app
