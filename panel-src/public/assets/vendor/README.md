# Aset pihak ketiga (self-hosted)

Semua CSS/JS/font/ikon panel dilayani dari server sendiri - tidak ada
request ke CDN (jsdelivr dll.), sehingga panel tetap utuh tanpa internet
dan Content-Security-Policy bisa memakai `'self'` saja. Diambil dari
registry npm dengan `npm pack`; integritas tarball dicocokkan dengan
`dist.integrity` registry.

| Folder | Paket npm | Integritas tarball | Lisensi | File yang dipakai |
|---|---|---|---|---|
| `bootstrap` | `bootstrap@5.3.3` | `sha512-8HLCdWgyoMguSO9o+aH+iuZ+aht+mzW0u3HIMzVu7Srrpv7EBBxTnrFlSCskwdY1+EOFQSm7uMJhNQHkdPcmjg==` | MIT (`bootstrap/LICENSE`) | `dist/css/bootstrap.min.css`, `dist/js/bootstrap.bundle.min.js` (tanpa diubah) |
| `bootstrap-icons` | `bootstrap-icons@1.11.3` | `sha512-+3lpHrCw/it2/7lBL15VR0HEumaBss0+f/Lb6ZvHISn1mlK83jjFpooTLsMWbIjJMDjDjOExMsTxnXSIT4k4ww==` | MIT (`bootstrap-icons/LICENSE`) | `font/bootstrap-icons.min.css`, `font/fonts/bootstrap-icons.woff2`/`.woff` (tanpa diubah) |
| `fonts` | `@fontsource/ibm-plex-sans@5.2.8` | `sha512-eztSXjDhPhcpxNIiGTgMebdLP9qS4rWkysuE1V7c+DjOR0qiezaiDaTwQE7bTnG5HxAY/8M43XKDvs3cYq6ZYQ==` | SIL OFL 1.1 (`fonts/LICENSE`) | `400/500/600.css` digabung ke `fonts.css`, hanya woff2 |
| `fonts` | `@fontsource/ibm-plex-mono@5.2.7` | `sha512-MKAb8qV+CaiMQn2B0dIi1OV3565NYzp3WN5b4oT6LTkk+F0jR6j0ZN+5BKJiIhffDC3rtBULsYZE65+0018z9w==` | SIL OFL 1.1 (`fonts/LICENSE`) | `400/500.css` digabung ke `fonts.css`, hanya woff2 |
| `simple-icons` | `simple-icons@13.21.0` | `sha512-LI5pVJPBv6oc79OMsffwb6kEqnmB8P1Cjg1crNUlhsxPETQ5UzbCKQdxU+7MW6+DD1qfPkla/vSKlLD4IfyXpQ==` | CC0 1.0 (`simple-icons/LICENSE.md`) | `icons/{php,nodedotjs,python,go,bun}.svg` (tanpa diubah) |

`qrcode-generator/` punya README sendiri. `codemirror/` = `codemirror@5.65.21`
(MIT), termasuk `addon/mode/simple.js` yang dibutuhkan mode Dockerfile.

Memperbarui: `npm pack <paket>@<versi>`, cocokkan
`sha512-$(openssl dgst -sha512 -binary <file>.tgz | base64 -w0)` dengan
`npm view <paket>@<versi> dist.integrity`, salin file yang sama, lalu
perbarui tabel ini dan checksum di bawah.

## SHA-256 file

```
f643d6fe7e679f9de3e16311600c5ef5cd6b098f7a3a8828fcc29255d2b33e62  bootstrap-icons/bootstrap-icons.min.css
bb1de989b83970f6f4e54de1cd974c5cba55b73582da5e1b225a6d0edf029483  bootstrap-icons/fonts/bootstrap-icons.woff
476adf42b40325098fcfa8b36ab3e769186bb4f6ce6a249753e2e1a9c22bf99e  bootstrap-icons/fonts/bootstrap-icons.woff2
3c8f27e6009ccfd710a905e6dcf12d0ee3c6f2ac7da05b0572d3e0d12e736fc8  bootstrap/css/bootstrap.min.css
0833b2e9c3a26c258476c46266e6877fc75218625162e0460be9a3a098a61c6c  bootstrap/js/bootstrap.bundle.min.js
7635422bd10ddbbcb0e0caa1154b928298f5c8319b8c00b30978d4395f4783ce  fonts/files/ibm-plex-mono-cyrillic-400-normal.woff2
1d89462e86cb8e87e7e9d6f6635605bd7c3081baca6caaecee84916bf7b60edc  fonts/files/ibm-plex-mono-cyrillic-500-normal.woff2
f8c22ec1804bd6966b70f43ac7c327025645b4c09597117fca2a5a6c750106fe  fonts/files/ibm-plex-mono-cyrillic-ext-400-normal.woff2
3febe5c7f22e4b07b4552738673c3dbe8bced2dc5f48b866edf7ccd9552d109a  fonts/files/ibm-plex-mono-cyrillic-ext-500-normal.woff2
08949f728dc52d528e69b1667d15c89a5686a4ee9a296ff90983985f99c380f7  fonts/files/ibm-plex-mono-latin-400-normal.woff2
01d285447409c8a588692162439a038b8cbd7871309ee20267b0d2d91c6e8e22  fonts/files/ibm-plex-mono-latin-500-normal.woff2
6bc0f226a5b7884a8170e3f62c63d7675609d4631bdc5931b5cdab81821f00eb  fonts/files/ibm-plex-mono-latin-ext-400-normal.woff2
6bb06407c97584b0867a959e05e8874693bfeb8c317de190811c51598f2d99ea  fonts/files/ibm-plex-mono-latin-ext-500-normal.woff2
62632b6375305e70ddcafdd895218e6ae41a184fcd280a69c739460604ca00a9  fonts/files/ibm-plex-mono-vietnamese-400-normal.woff2
781633d95de88040fb77141d1e65d928c87c0144691fbc74da5a64d137a7e910  fonts/files/ibm-plex-mono-vietnamese-500-normal.woff2
69afad88a0740b6e5647f1104c9176a261f1ad9d60202f605456a983799752e9  fonts/files/ibm-plex-sans-cyrillic-400-normal.woff2
200be3a2a6b1789fb8824a4a74c7cccb7137e83fde6200ea78d8829f99d43546  fonts/files/ibm-plex-sans-cyrillic-500-normal.woff2
730becc6f005c18c31440f14d34677f2704a85e6afffd4bee6a64d5c95f45a55  fonts/files/ibm-plex-sans-cyrillic-600-normal.woff2
e2580ad78906551e1f9ad621f608cd16ce4d5a992e53c651dd6b3504547576f2  fonts/files/ibm-plex-sans-cyrillic-ext-400-normal.woff2
08578d906af6d986d12d966d91bf9e76a00ebb74288d5c0eb6fe27dbebe1975a  fonts/files/ibm-plex-sans-cyrillic-ext-500-normal.woff2
d60d3d0b182753d5640e372c57669f508b79172ac4ff6b460d987ddd34cac199  fonts/files/ibm-plex-sans-cyrillic-ext-600-normal.woff2
02296067bc904d2ad19b49445bdaf6586cc44704e668e16e248f708e5005a290  fonts/files/ibm-plex-sans-greek-400-normal.woff2
8cb6e20b4dbbaa5f7b479d4a68cc91d3d6b370eebcd888cae9ab01052e5483f2  fonts/files/ibm-plex-sans-greek-500-normal.woff2
0a9ebd9019415ee9f161b38fb24b5ee7736e2c8b85bf1e79e1e4c7c0010d55cb  fonts/files/ibm-plex-sans-greek-600-normal.woff2
3b646991d30055a93a4ecc499713d4347953a74a947ecab435ab72070cbdab0e  fonts/files/ibm-plex-sans-latin-400-normal.woff2
0717336fb31fcdcde4b8deb3675bb4a0f7f6d484864afcd6751ac29975962203  fonts/files/ibm-plex-sans-latin-500-normal.woff2
8960851d691c054ed38e259bdcf1a6190d157b4203ed5bb32c632a863fb8ec2f  fonts/files/ibm-plex-sans-latin-600-normal.woff2
c93d2a12aaa280f68b9ab7b726ff8dfedda67c99ef9abed047c1847a1cc6d583  fonts/files/ibm-plex-sans-latin-ext-400-normal.woff2
2846035d85100f84c79393f80f1442d4ee720129ab8b3ffa8969aae281db8c6c  fonts/files/ibm-plex-sans-latin-ext-500-normal.woff2
b25dfd4f979e442ae1e25cd0894463434cf01ba21ac1a35d39f4a82bd4cc060e  fonts/files/ibm-plex-sans-latin-ext-600-normal.woff2
771538f7f26551bd13ab97d585de6ce7ebe3b432837999d5b743391b48f4946a  fonts/files/ibm-plex-sans-vietnamese-400-normal.woff2
85ba3d9c2488a813bbf1d60da3a848bce4a97ac8c8a539289d8524aef6c471f9  fonts/files/ibm-plex-sans-vietnamese-500-normal.woff2
5d34b803637befe3714d55d383d9149692c39838c8deb45c8cbdd43b0fd09b98  fonts/files/ibm-plex-sans-vietnamese-600-normal.woff2
1e694db2bbb820ab3a007ca830b00370fe40ea9f4f361a404d3d2c5732175981  fonts/fonts.css
f356fc1ec5659e73e9b1e881ef2785a4fc4e0e3d82b446e6484f55303546dc6d  simple-icons/bun.svg
36a745fe15584bf138d02ae6abcbdd155bc1cd4f4976634ad34861b2059db559  simple-icons/go.svg
021851b758cde7d3e04819c3ac02047d0ff281c712e8387afa0c76a6dac6db6c  simple-icons/nodedotjs.svg
cd1beaa0dde7e765b5d2cbae786c1f6db967f72073eb7b9f9bbc63da55b9d0f6  simple-icons/php.svg
ad9468e1c4903f73ae7eebfbe980f0f727a10db695be3d914e7d8bd25356a862  simple-icons/python.svg
```
