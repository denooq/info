# Корневые сертификаты НУЦ РК для входа по ЭЦП

`bin/eds-verify.php` загружает в KalkanCrypt сертификаты каталога выбранного окружения (`auth.eds.environment`):

- `production/` — рабочие ключи НУЦ РК (ГОСТ 2022);
- `test/` — тестовые ключи из SDK НУЦ, только для проверки на стенде.

Файлы взяты из SDK НУЦ РК (`ca-certs/production2022`, `ca-certs/test2022`). При замене сверить SHA-256:

| Файл | SHA-256 | Действует до |
| --- | --- | --- |
| `production/root_gost_2022.pem` | `91dcd1090a829f776af5a0581baec4a0f1f9c01e4016e073ecc2666b94843135` | 08.09.2045 |
| `production/nca_gost_2022.pem` | `569c840010abab9aa9a7985047aa6438afa1440a8f55e7c4b426dc1a76b64ac9` | 07.09.2045 |
| `test/root_test_gost_2022.pem` | `c1c55a58e454f5363b0467ac00afb5cd5690b79ac49d527f8068cabbdffb1508` | 07.07.2032 |
| `test/nca_gost2022_test.pem` | `10fe138db63be59c276764b5cd5bdc87fce54638033c90bbb718fdbe35933243` | 04.07.2032 |

Проверка: `openssl x509 -noout -subject -enddate -in <файл>`.
