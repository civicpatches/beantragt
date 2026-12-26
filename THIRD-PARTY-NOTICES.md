# Drittanbieterhinweise zum Backend

Die Paketstände aus der S3-Bestandsaufnahme sind unten aufgeführt. Abhängigkeiten behalten ihre jeweiligen Lizenzen. Bei einem Release wird das Inventar mit `composer.lock`, den installierten Drupal-Abhängigkeiten und `services/docgen/package-lock.json` abgeglichen. Beim Weitergeben von Images gehören die Originalhinweise der tatsächlich enthaltenen Komponenten und Schriften zum Paket. Gotenberg, veraPDF und die Basisimages werden separat bezogen.

## Docgen

| Paket | Fassung | Lizenz laut Lock | Art | Originaldateien im Tarball | Beleg |
|---|---|---|---|---|---|
| `@xmldom/xmldom` | `0.9.12` | MIT | Direkt | `package/LICENSE` | `services/docgen/package-lock.json:20` |
| `docxtemplater` | `3.71.0` | MIT | Direkt | `package/LICENSE.md` | `services/docgen/package-lock.json:29` |
| `pako` | `2.2.0` | (MIT AND Zlib) | Transitiv | `package/LICENSE` | `services/docgen/package-lock.json:41` |
| `pizzip` | `3.3.0` | (MIT OR GPL-3.0) | Direkt | `package/LICENSE.markdown`, `package/es6/license_header.js`, `package/js/license_header.js`, `package/utils/LICENSE.markdown`, `package/utils/es6/license_header.js`, `package/ziploom/js/license_header.js` | `services/docgen/package-lock.json:57` |

## Composer

<details>
<summary>Alle 201 Paketstände</summary>

| Paket | Fassung | Lizenz laut Lock | Art | Beleg |
|---|---|---|---|---|
| `asm89/stack-cors` | `v2.4.0` | MIT | Laufzeit | `composer.lock:10` |
| `brick/math` | `1.0.0` | MIT | Laufzeit | `composer.lock:67` |
| `chi-teck/drupal-code-generator` | `4.2.0` | GPL-2.0-or-later | Laufzeit | `composer.lock:128` |
| `chillerlan/php-qrcode` | `5.0.5` | MIT, Apache-2.0 | Laufzeit | `composer.lock:189` |
| `chillerlan/php-settings-container` | `3.3.0` | MIT | Laufzeit | `composer.lock:282` |
| `composer/installers` | `v2.4.0` | MIT | Laufzeit | `composer.lock:351` |
| `composer/semver` | `3.4.4` | MIT | Laufzeit | `composer.lock:493` |
| `consolidation/annotated-command` | `4.10.4` | MIT | Laufzeit | `composer.lock:571` |
| `consolidation/config` | `3.2.0` | MIT | Laufzeit | `composer.lock:627` |
| `consolidation/filter-via-dot-access-data` | `2.0.3` | MIT | Laufzeit | `composer.lock:687` |
| `consolidation/log` | `3.1.1` | MIT | Laufzeit | `composer.lock:737` |
| `consolidation/output-formatters` | `4.7.0` | MIT | Laufzeit | `composer.lock:789` |
| `consolidation/robo` | `5.1.1` | MIT | Laufzeit | `composer.lock:843` |
| `consolidation/site-alias` | `4.1.2` | MIT | Laufzeit | `composer.lock:916` |
| `consolidation/site-process` | `5.4.2` | MIT | Laufzeit | `composer.lock:975` |
| `defuse/php-encryption` | `v2.4.0` | MIT | Laufzeit | `composer.lock:1032` |
| `dflydev/dot-access-data` | `v3.0.3` | MIT | Laufzeit | `composer.lock:1099` |
| `doctrine/lexer` | `3.0.3` | MIT | Laufzeit | `composer.lock:1174` |
| `drupal/core` | `11.4.15` | GPL-2.0-or-later | Laufzeit | `composer.lock:1250` |
| `drupal/core-composer-scaffold` | `11.4.15` | GPL-2.0-or-later | Laufzeit | `composer.lock:1445` |
| `drupal/core-recommended` | `11.4.15` | GPL-2.0-or-later | Laufzeit | `composer.lock:1496` |
| `drupal/encrypt` | `3.3.0` | GPL-2.0-or-later | Laufzeit | `composer.lock:1577` |
| `drupal/entity` | `1.8.0` | GPL-2.0-or-later | Laufzeit | `composer.lock:1651` |
| `drupal/field_encrypt` | `4.1.0` | GPL-2.0-or-later | Laufzeit | `composer.lock:1728` |
| `drupal/flexible_permissions` | `2.0.1` | GPL-2.0-or-later | Laufzeit | `composer.lock:1784` |
| `drupal/gin` | `5.0.16` | GPL-2.0-or-later | Laufzeit | `composer.lock:1838` |
| `drupal/gin_login` | `2.1.5` | GPL-2.0+ | Laufzeit | `composer.lock:1904` |
| `drupal/gin_toolbar` | `3.0.3` | GPL-2.0+ | Laufzeit | `composer.lock:1970` |
| `drupal/group` | `3.3.5` | GPL-2.0-or-later | Laufzeit | `composer.lock:2033` |
| `drupal/json_form_widget` | `1.0.1` | GPL-2.0-or-later | Laufzeit | `composer.lock:2089` |
| `drupal/jsonapi_extras` | `3.28.0` | GPL-2.0-or-later | Laufzeit | `composer.lock:2149` |
| `drupal/key` | `1.22.0` | GPL-2.0-or-later | Laufzeit | `composer.lock:2211` |
| `drupal/real_aes` | `2.6.0` | GPL-2.0-or-later | Laufzeit | `composer.lock:2286` |
| `drupal/select2` | `2.0.0` | GPL-2.0-or-later | Laufzeit | `composer.lock:2340` |
| `drupal/select_or_other` | `4.2.2` | GPL-2.0-or-later | Laufzeit | `composer.lock:2397` |
| `drush/drush` | `13.7.2` | GPL-2.0-or-later | Laufzeit | `composer.lock:2469` |
| `e0ipso/shaper` | `1.2.7` | GPL-2.0 | Laufzeit | `composer.lock:2618` |
| `egulias/email-validator` | `4.0.5` | MIT | Laufzeit | `composer.lock:2664` |
| `grasmash/expander` | `3.0.1` | MIT | Laufzeit | `composer.lock:2732` |
| `grasmash/yaml-cli` | `3.2.1` | MIT | Laufzeit | `composer.lock:2784` |
| `guzzlehttp/guzzle` | `7.19.1` | MIT | Laufzeit | `composer.lock:2840` |
| `guzzlehttp/promises` | `2.6.2` | MIT | Laufzeit | `composer.lock:2969` |
| `guzzlehttp/psr7` | `2.13.8` | MIT | Laufzeit | `composer.lock:3054` |
| `justinrainbow/json-schema` | `6.8.2` | MIT | Laufzeit | `composer.lock:3174` |
| `laravel/prompts` | `v0.3.16` | MIT | Laufzeit | `composer.lock:3250` |
| `league/container` | `4.2.5` | MIT | Laufzeit | `composer.lock:3309` |
| `marc-mabe/php-enum` | `v4.7.2` | BSD-3-Clause | Laufzeit | `composer.lock:3391` |
| `masterminds/html5` | `2.12.0` | MIT | Laufzeit | `composer.lock:3465` |
| `mck89/peast` | `v1.17.7` | BSD-3-Clause | Laufzeit | `composer.lock:3534` |
| `nikic/php-parser` | `v5.10.0` | BSD-3-Clause | Laufzeit | `composer.lock:3584` |
| `onelogin/php-saml` | `4.6.0` | MIT | Laufzeit | `composer.lock:3642` |
| `opis/json-schema` | `2.6.0` | Apache-2.0 | Laufzeit | `composer.lock:3706` |
| `opis/string` | `2.1.0` | Apache-2.0 | Laufzeit | `composer.lock:3771` |
| `opis/uri` | `1.1.0` | Apache-2.0 | Laufzeit | `composer.lock:3833` |
| `paragonie/constant_time_encoding` | `v3.1.5` | MIT | Laufzeit | `composer.lock:3896` |
| `paragonie/random_compat` | `v9.99.100` | MIT | Laufzeit | `composer.lock:3965` |
| `pear/archive_tar` | `1.6.1` | BSD-2-Clause | Laufzeit | `composer.lock:4016` |
| `pear/console_getopt` | `v1.4.3` | BSD-2-Clause | Laufzeit | `composer.lock:4087` |
| `pear/pear-core-minimal` | `v1.10.18` | BSD-3-Clause | Laufzeit | `composer.lock:4139` |
| `pear/pear_exception` | `v1.0.2` | BSD-2-Clause | Laufzeit | `composer.lock:4189` |
| `phootwork/collection` | `v3.2.3` | MIT | Laufzeit | `composer.lock:4249` |
| `phootwork/lang` | `v3.2.3` | MIT | Laufzeit | `composer.lock:4304` |
| `php-tuf/composer-stager` | `v2.1.1` | MIT | Laufzeit | `composer.lock:4353` |
| `phpowermove/docblock` | `v4.0` | MIT | Laufzeit | `composer.lock:4428` |
| `phpseclib/phpseclib` | `3.0.60` | MIT | Laufzeit | `composer.lock:4480` |
| `psr/clock` | `1.0.0` | MIT | Laufzeit | `composer.lock:4592` |
| `psr/container` | `2.0.2` | MIT | Laufzeit | `composer.lock:4640` |
| `psr/event-dispatcher` | `1.0.0` | MIT | Laufzeit | `composer.lock:4694` |
| `psr/http-client` | `1.0.3` | MIT | Laufzeit | `composer.lock:4745` |
| `psr/http-factory` | `1.1.0` | MIT | Laufzeit | `composer.lock:4798` |
| `psr/http-message` | `2.0` | MIT | Laufzeit | `composer.lock:4854` |
| `psr/log` | `3.0.2` | MIT | Laufzeit | `composer.lock:4908` |
| `psy/psysh` | `v0.12.22` | MIT | Laufzeit | `composer.lock:4959` |
| `ralouphie/getallheaders` | `3.0.3` | MIT | Laufzeit | `composer.lock:5038` |
| `revolt/event-loop` | `v1.0.9` | MIT | Laufzeit | `composer.lock:5083` |
| `robrichards/xmlseclibs` | `4.0.2` | BSD-3-Clause | Laufzeit | `composer.lock:5156` |
| `sebastian/diff` | `6.0.2` | BSD-3-Clause | Laufzeit | `composer.lock:5201` |
| `spomky-labs/pki-framework` | `1.6.5` | MIT | Laufzeit | `composer.lock:5269` |
| `symfony/console` | `v7.4.27` | MIT | Laufzeit | `composer.lock:5369` |
| `symfony/dependency-injection` | `v7.4.27` | MIT | Laufzeit | `composer.lock:5468` |
| `symfony/deprecation-contracts` | `v3.8.1` | MIT | Laufzeit | `composer.lock:5553` |
| `symfony/error-handler` | `v7.4.27` | MIT | Laufzeit | `composer.lock:5625` |
| `symfony/event-dispatcher` | `v7.4.17` | MIT | Laufzeit | `composer.lock:5708` |
| `symfony/event-dispatcher-contracts` | `v3.8.1` | MIT | Laufzeit | `composer.lock:5794` |
| `symfony/filesystem` | `v7.4.27` | MIT | Laufzeit | `composer.lock:5875` |
| `symfony/finder` | `v7.4.27` | MIT | Laufzeit | `composer.lock:5946` |
| `symfony/http-foundation` | `v7.4.27` | MIT | Laufzeit | `composer.lock:6015` |
| `symfony/http-kernel` | `v7.4.27` | MIT | Laufzeit | `composer.lock:6099` |
| `symfony/mailer` | `v7.4.27` | MIT | Laufzeit | `composer.lock:6220` |
| `symfony/mime` | `v7.4.27` | MIT | Laufzeit | `composer.lock:6306` |
| `symfony/polyfill-ctype` | `v1.37.0` | MIT | Laufzeit | `composer.lock:6396` |
| `symfony/polyfill-iconv` | `v1.43.0` | MIT | Laufzeit | `composer.lock:6480` |
| `symfony/polyfill-intl-grapheme` | `v1.44.1` | MIT | Laufzeit | `composer.lock:6565` |
| `symfony/polyfill-intl-idn` | `v1.43.0` | MIT | Laufzeit | `composer.lock:6648` |
| `symfony/polyfill-intl-normalizer` | `v1.43.0` | MIT | Laufzeit | `composer.lock:6736` |
| `symfony/polyfill-mbstring` | `v1.44.1` | MIT | Laufzeit | `composer.lock:6822` |
| `symfony/polyfill-php80` | `v1.43.0` | MIT | Laufzeit | `composer.lock:6908` |
| `symfony/polyfill-php81` | `v1.38.1` | MIT | Laufzeit | `composer.lock:6993` |
| `symfony/polyfill-php83` | `v1.44.1` | MIT | Laufzeit | `composer.lock:7074` |
| `symfony/polyfill-php84` | `v1.43.0` | MIT | Laufzeit | `composer.lock:7155` |
| `symfony/polyfill-php85` | `v1.44.0` | MIT | Laufzeit | `composer.lock:7236` |
| `symfony/polyfill-php86` | `v1.44.1` | MIT | Laufzeit | `composer.lock:7317` |
| `symfony/process` | `v7.4.27` | MIT | Laufzeit | `composer.lock:7398` |
| `symfony/psr-http-message-bridge` | `v7.4.27` | MIT | Laufzeit | `composer.lock:7464` |
| `symfony/routing` | `v7.4.27` | MIT | Laufzeit | `composer.lock:7553` |
| `symfony/runtime` | `v7.4.26` | MIT | Laufzeit | `composer.lock:7639` |
| `symfony/serializer` | `v7.4.27` | MIT | Laufzeit | `composer.lock:7725` |
| `symfony/service-contracts` | `v3.8.1` | MIT | Laufzeit | `composer.lock:7830` |
| `symfony/string` | `v7.4.27` | MIT | Laufzeit | `composer.lock:7918` |
| `symfony/translation-contracts` | `v3.8.1` | MIT | Laufzeit | `composer.lock:8010` |
| `symfony/validator` | `v7.4.27` | MIT | Laufzeit | `composer.lock:8093` |
| `symfony/var-dumper` | `v7.4.26` | MIT | Laufzeit | `composer.lock:8198` |
| `symfony/var-exporter` | `v7.4.27` | MIT | Laufzeit | `composer.lock:8286` |
| `symfony/yaml` | `v7.4.27` | MIT | Laufzeit | `composer.lock:8368` |
| `twig/html-extra` | `v3.31.1` | MIT | Laufzeit | `composer.lock:8445` |
| `twig/twig` | `v3.32.1` | BSD-3-Clause | Laufzeit | `composer.lock:8514` |
| `web-token/jwt-library` | `4.2.10` | MIT | Laufzeit | `composer.lock:8595` |
| `behat/mink` | `v1.13.0` | MIT | Entwicklung | `composer.lock:8687` |
| `behat/mink-browserkit-driver` | `v2.3.0` | MIT | Entwicklung | `composer.lock:8755` |
| `colinodell/psr-testlogger` | `v1.3.1` | MIT | Entwicklung | `composer.lock:8824` |
| `composer/ca-bundle` | `1.6.2` | MIT | Entwicklung | `composer.lock:8904` |
| `composer/class-map-generator` | `1.9.1` | MIT | Entwicklung | `composer.lock:8977` |
| `composer/composer` | `2.11.4` | MIT | Entwicklung | `composer.lock:9047` |
| `composer/metadata-minifier` | `1.0.1` | MIT | Entwicklung | `composer.lock:9163` |
| `composer/pcre` | `3.4.0` | MIT | Entwicklung | `composer.lock:9229` |
| `composer/spdx-licenses` | `1.6.0` | MIT | Entwicklung | `composer.lock:9306` |
| `composer/xdebug-handler` | `3.1.1` | MIT | Entwicklung | `composer.lock:9383` |
| `dealerdirect/phpcodesniffer-composer-installer` | `v1.2.1` | MIT | Entwicklung | `composer.lock:9446` |
| `doctrine/deprecations` | `1.2.0` | MIT | Entwicklung | `composer.lock:9543` |
| `doctrine/instantiator` | `2.2.0` | MIT | Entwicklung | `composer.lock:9592` |
| `drupal/coder` | `8.3.31` | GPL-2.0-or-later | Entwicklung | `composer.lock:9662` |
| `drupal/core-dev` | `11.4.15` | GPL-2.0-or-later | Entwicklung | `composer.lock:9714` |
| `google/protobuf` | `v5.37.0` | BSD-3-Clause | Entwicklung | `composer.lock:9775` |
| `lullabot/mink-selenium2-driver` | `v1.7.4` | MIT | Entwicklung | `composer.lock:9820` |
| `lullabot/php-webdriver` | `v2.0.7` | Apache-2.0 | Entwicklung | `composer.lock:9893` |
| `mglaman/phpstan-drupal` | `2.4.0` | MIT | Entwicklung | `composer.lock:9942` |
| `micheh/phpcs-gitlab` | `2.1.0` | BSD-3-Clause | Entwicklung | `composer.lock:10045` |
| `mikey179/vfsstream` | `v1.6.12` | BSD-3-Clause | Entwicklung | `composer.lock:10099` |
| `myclabs/deep-copy` | `1.14.0` | MIT | Entwicklung | `composer.lock:10152` |
| `nyholm/psr7-server` | `1.1.0` | MIT | Entwicklung | `composer.lock:10213` |
| `open-telemetry/api` | `1.13.0` | Apache-2.0 | Entwicklung | `composer.lock:10280` |
| `open-telemetry/context` | `1.7.0` | Apache-2.0 | Entwicklung | `composer.lock:10358` |
| `open-telemetry/exporter-otlp` | `1.7.0` | Apache-2.0 | Entwicklung | `composer.lock:10417` |
| `open-telemetry/gen-otlp-protobuf` | `1.11.1` | Apache-2.0 | Entwicklung | `composer.lock:10488` |
| `open-telemetry/sdk` | `1.19.0` | Apache-2.0 | Entwicklung | `composer.lock:10555` |
| `open-telemetry/sem-conv` | `1.45.1` | Apache-2.0 | Entwicklung | `composer.lock:10657` |
| `phar-io/manifest` | `2.0.4` | BSD-3-Clause | Entwicklung | `composer.lock:10715` |
| `phar-io/version` | `3.2.1` | BSD-3-Clause | Entwicklung | `composer.lock:10783` |
| `php-http/discovery` | `1.21.0` | MIT | Entwicklung | `composer.lock:10835` |
| `php-http/guzzle7-adapter` | `1.1.0` | MIT | Entwicklung | `composer.lock:10914` |
| `php-http/httplug` | `2.4.1` | MIT | Entwicklung | `composer.lock:10974` |
| `php-http/promise` | `1.3.1` | MIT | Entwicklung | `composer.lock:11032` |
| `phpdocumentor/reflection-common` | `2.2.1` | MIT | Entwicklung | `composer.lock:11085` |
| `phpdocumentor/reflection-docblock` | `6.0.3` | MIT | Entwicklung | `composer.lock:11144` |
| `phpdocumentor/type-resolver` | `2.1.0` | MIT | Entwicklung | `composer.lock:11210` |
| `phpspec/prophecy` | `v1.27.0` | MIT | Entwicklung | `composer.lock:11269` |
| `phpspec/prophecy-phpunit` | `v2.5.0` | MIT | Entwicklung | `composer.lock:11341` |
| `phpstan/extension-installer` | `1.4.3` | MIT | Entwicklung | `composer.lock:11397` |
| `phpstan/phpdoc-parser` | `2.4.1` | MIT | Entwicklung | `composer.lock:11446` |
| `phpstan/phpstan` | `2.3.6` | MIT | Entwicklung | `composer.lock:11494` |
| `phpstan/phpstan-deprecation-rules` | `2.0.5` | MIT | Entwicklung | `composer.lock:11559` |
| `phpstan/phpstan-phpunit` | `2.1.2` | MIT | Entwicklung | `composer.lock:11611` |
| `phpunit/php-code-coverage` | `11.0.12` | BSD-3-Clause | Entwicklung | `composer.lock:11670` |
| `phpunit/php-file-iterator` | `5.1.1` | BSD-3-Clause | Entwicklung | `composer.lock:11761` |
| `phpunit/php-invoker` | `5.0.1` | BSD-3-Clause | Entwicklung | `composer.lock:11835` |
| `phpunit/php-text-template` | `4.0.1` | BSD-3-Clause | Entwicklung | `composer.lock:11900` |
| `phpunit/php-timer` | `7.0.1` | BSD-3-Clause | Entwicklung | `composer.lock:11961` |
| `phpunit/phpunit` | `11.5.58` | BSD-3-Clause | Entwicklung | `composer.lock:12022` |
| `ramsey/collection` | `2.1.1` | MIT | Entwicklung | `composer.lock:12117` |
| `ramsey/uuid` | `4.10.0` | MIT | Entwicklung | `composer.lock:12194` |
| `react/promise` | `v3.3.0` | MIT | Entwicklung | `composer.lock:12272` |
| `sebastian/cli-parser` | `3.0.2` | BSD-3-Clause | Entwicklung | `composer.lock:12346` |
| `sebastian/code-unit` | `3.0.3` | BSD-3-Clause | Entwicklung | `composer.lock:12404` |
| `sebastian/code-unit-reverse-lookup` | `4.0.1` | BSD-3-Clause | Entwicklung | `composer.lock:12462` |
| `sebastian/comparator` | `6.3.3` | BSD-3-Clause | Entwicklung | `composer.lock:12519` |
| `sebastian/complexity` | `4.0.1` | BSD-3-Clause | Entwicklung | `composer.lock:12612` |
| `sebastian/environment` | `7.2.1` | BSD-3-Clause | Entwicklung | `composer.lock:12671` |
| `sebastian/exporter` | `6.3.2` | BSD-3-Clause | Entwicklung | `composer.lock:12748` |
| `sebastian/global-state` | `7.0.2` | BSD-3-Clause | Entwicklung | `composer.lock:12839` |
| `sebastian/lines-of-code` | `3.0.1` | BSD-3-Clause | Entwicklung | `composer.lock:12902` |
| `sebastian/object-enumerator` | `6.0.1` | BSD-3-Clause | Entwicklung | `composer.lock:12961` |
| `sebastian/object-reflector` | `4.0.1` | BSD-3-Clause | Entwicklung | `composer.lock:13020` |
| `sebastian/recursion-context` | `6.0.3` | BSD-3-Clause | Entwicklung | `composer.lock:13077` |
| `sebastian/type` | `5.1.3` | BSD-3-Clause | Entwicklung | `composer.lock:13154` |
| `sebastian/version` | `5.0.2` | BSD-3-Clause | Entwicklung | `composer.lock:13224` |
| `seld/jsonlint` | `1.12.4` | MIT | Entwicklung | `composer.lock:13279` |
| `seld/phar-utils` | `1.2.3` | MIT | Entwicklung | `composer.lock:13340` |
| `seld/signal-handler` | `2.0.2` | MIT | Entwicklung | `composer.lock:13389` |
| `sirbrillig/phpcs-variable-analysis` | `v2.13.0` | BSD-2-Clause | Entwicklung | `composer.lock:13451` |
| `slevomat/coding-standard` | `8.22.1` | MIT | Entwicklung | `composer.lock:13508` |
| `squizlabs/php_codesniffer` | `3.13.6` | BSD-3-Clause | Entwicklung | `composer.lock:13574` |
| `staabm/side-effects-detector` | `1.0.5` | MIT | Entwicklung | `composer.lock:13654` |
| `symfony/browser-kit` | `v7.4.27` | MIT | Entwicklung | `composer.lock:13707` |
| `symfony/css-selector` | `v7.4.26` | MIT | Entwicklung | `composer.lock:13785` |
| `symfony/dom-crawler` | `v7.4.27` | MIT | Entwicklung | `composer.lock:13855` |
| `symfony/lock` | `v7.4.26` | MIT | Entwicklung | `composer.lock:13928` |
| `symfony/polyfill-php73` | `v1.37.0` | MIT | Entwicklung | `composer.lock:14012` |
| `tbachert/spi` | `v1.0.5` | Apache-2.0 | Entwicklung | `composer.lock:14093` |
| `theseer/tokenizer` | `1.3.1` | BSD-3-Clause | Entwicklung | `composer.lock:14146` |
| `webflo/drupal-finder` | `1.3.1` | GPL-2.0-or-later | Entwicklung | `composer.lock:14197` |
| `webmozart/assert` | `2.6.0` | MIT | Entwicklung | `composer.lock:14244` |

</details>

## English translation (the German text above is authoritative)

### Third-party notices for the backend

The package versions recorded in the S3 inventory are listed below. Dependencies retain their respective licenses. At release time, the inventory is checked against `composer.lock`, the installed Drupal dependencies and `services/docgen/package-lock.json`. Images are distributed with the original notices for the components and fonts they contain. Gotenberg, veraPDF and the base images are obtained separately.

#### Docgen

| Package | Version | License in the lockfile | Type | Original files in the tarball | Evidence |
|---|---|---|---|---|---|
| `@xmldom/xmldom` | `0.9.12` | MIT | Direct | `package/LICENSE` | `services/docgen/package-lock.json:20` |
| `docxtemplater` | `3.71.0` | MIT | Direct | `package/LICENSE.md` | `services/docgen/package-lock.json:29` |
| `pako` | `2.2.0` | (MIT AND Zlib) | Transitive | `package/LICENSE` | `services/docgen/package-lock.json:41` |
| `pizzip` | `3.3.0` | (MIT OR GPL-3.0) | Direct | `package/LICENSE.markdown`, `package/es6/license_header.js`, `package/js/license_header.js`, `package/utils/LICENSE.markdown`, `package/utils/es6/license_header.js`, `package/ziploom/js/license_header.js` | `services/docgen/package-lock.json:57` |

#### Composer

<details>
<summary>All 201 package versions</summary>

| Package | Version | License in the lockfile | Type | Evidence |
|---|---|---|---|---|
| `asm89/stack-cors` | `v2.4.0` | MIT | Runtime | `composer.lock:10` |
| `brick/math` | `1.0.0` | MIT | Runtime | `composer.lock:67` |
| `chi-teck/drupal-code-generator` | `4.2.0` | GPL-2.0-or-later | Runtime | `composer.lock:128` |
| `chillerlan/php-qrcode` | `5.0.5` | MIT, Apache-2.0 | Runtime | `composer.lock:189` |
| `chillerlan/php-settings-container` | `3.3.0` | MIT | Runtime | `composer.lock:282` |
| `composer/installers` | `v2.4.0` | MIT | Runtime | `composer.lock:351` |
| `composer/semver` | `3.4.4` | MIT | Runtime | `composer.lock:493` |
| `consolidation/annotated-command` | `4.10.4` | MIT | Runtime | `composer.lock:571` |
| `consolidation/config` | `3.2.0` | MIT | Runtime | `composer.lock:627` |
| `consolidation/filter-via-dot-access-data` | `2.0.3` | MIT | Runtime | `composer.lock:687` |
| `consolidation/log` | `3.1.1` | MIT | Runtime | `composer.lock:737` |
| `consolidation/output-formatters` | `4.7.0` | MIT | Runtime | `composer.lock:789` |
| `consolidation/robo` | `5.1.1` | MIT | Runtime | `composer.lock:843` |
| `consolidation/site-alias` | `4.1.2` | MIT | Runtime | `composer.lock:916` |
| `consolidation/site-process` | `5.4.2` | MIT | Runtime | `composer.lock:975` |
| `defuse/php-encryption` | `v2.4.0` | MIT | Runtime | `composer.lock:1032` |
| `dflydev/dot-access-data` | `v3.0.3` | MIT | Runtime | `composer.lock:1099` |
| `doctrine/lexer` | `3.0.3` | MIT | Runtime | `composer.lock:1174` |
| `drupal/core` | `11.4.15` | GPL-2.0-or-later | Runtime | `composer.lock:1250` |
| `drupal/core-composer-scaffold` | `11.4.15` | GPL-2.0-or-later | Runtime | `composer.lock:1445` |
| `drupal/core-recommended` | `11.4.15` | GPL-2.0-or-later | Runtime | `composer.lock:1496` |
| `drupal/encrypt` | `3.3.0` | GPL-2.0-or-later | Runtime | `composer.lock:1577` |
| `drupal/entity` | `1.8.0` | GPL-2.0-or-later | Runtime | `composer.lock:1651` |
| `drupal/field_encrypt` | `4.1.0` | GPL-2.0-or-later | Runtime | `composer.lock:1728` |
| `drupal/flexible_permissions` | `2.0.1` | GPL-2.0-or-later | Runtime | `composer.lock:1784` |
| `drupal/gin` | `5.0.16` | GPL-2.0-or-later | Runtime | `composer.lock:1838` |
| `drupal/gin_login` | `2.1.5` | GPL-2.0+ | Runtime | `composer.lock:1904` |
| `drupal/gin_toolbar` | `3.0.3` | GPL-2.0+ | Runtime | `composer.lock:1970` |
| `drupal/group` | `3.3.5` | GPL-2.0-or-later | Runtime | `composer.lock:2033` |
| `drupal/json_form_widget` | `1.0.1` | GPL-2.0-or-later | Runtime | `composer.lock:2089` |
| `drupal/jsonapi_extras` | `3.28.0` | GPL-2.0-or-later | Runtime | `composer.lock:2149` |
| `drupal/key` | `1.22.0` | GPL-2.0-or-later | Runtime | `composer.lock:2211` |
| `drupal/real_aes` | `2.6.0` | GPL-2.0-or-later | Runtime | `composer.lock:2286` |
| `drupal/select2` | `2.0.0` | GPL-2.0-or-later | Runtime | `composer.lock:2340` |
| `drupal/select_or_other` | `4.2.2` | GPL-2.0-or-later | Runtime | `composer.lock:2397` |
| `drush/drush` | `13.7.2` | GPL-2.0-or-later | Runtime | `composer.lock:2469` |
| `e0ipso/shaper` | `1.2.7` | GPL-2.0 | Runtime | `composer.lock:2618` |
| `egulias/email-validator` | `4.0.5` | MIT | Runtime | `composer.lock:2664` |
| `grasmash/expander` | `3.0.1` | MIT | Runtime | `composer.lock:2732` |
| `grasmash/yaml-cli` | `3.2.1` | MIT | Runtime | `composer.lock:2784` |
| `guzzlehttp/guzzle` | `7.19.1` | MIT | Runtime | `composer.lock:2840` |
| `guzzlehttp/promises` | `2.6.2` | MIT | Runtime | `composer.lock:2969` |
| `guzzlehttp/psr7` | `2.13.8` | MIT | Runtime | `composer.lock:3054` |
| `justinrainbow/json-schema` | `6.8.2` | MIT | Runtime | `composer.lock:3174` |
| `laravel/prompts` | `v0.3.16` | MIT | Runtime | `composer.lock:3250` |
| `league/container` | `4.2.5` | MIT | Runtime | `composer.lock:3309` |
| `marc-mabe/php-enum` | `v4.7.2` | BSD-3-Clause | Runtime | `composer.lock:3391` |
| `masterminds/html5` | `2.12.0` | MIT | Runtime | `composer.lock:3465` |
| `mck89/peast` | `v1.17.7` | BSD-3-Clause | Runtime | `composer.lock:3534` |
| `nikic/php-parser` | `v5.10.0` | BSD-3-Clause | Runtime | `composer.lock:3584` |
| `onelogin/php-saml` | `4.6.0` | MIT | Runtime | `composer.lock:3642` |
| `opis/json-schema` | `2.6.0` | Apache-2.0 | Runtime | `composer.lock:3706` |
| `opis/string` | `2.1.0` | Apache-2.0 | Runtime | `composer.lock:3771` |
| `opis/uri` | `1.1.0` | Apache-2.0 | Runtime | `composer.lock:3833` |
| `paragonie/constant_time_encoding` | `v3.1.5` | MIT | Runtime | `composer.lock:3896` |
| `paragonie/random_compat` | `v9.99.100` | MIT | Runtime | `composer.lock:3965` |
| `pear/archive_tar` | `1.6.1` | BSD-2-Clause | Runtime | `composer.lock:4016` |
| `pear/console_getopt` | `v1.4.3` | BSD-2-Clause | Runtime | `composer.lock:4087` |
| `pear/pear-core-minimal` | `v1.10.18` | BSD-3-Clause | Runtime | `composer.lock:4139` |
| `pear/pear_exception` | `v1.0.2` | BSD-2-Clause | Runtime | `composer.lock:4189` |
| `phootwork/collection` | `v3.2.3` | MIT | Runtime | `composer.lock:4249` |
| `phootwork/lang` | `v3.2.3` | MIT | Runtime | `composer.lock:4304` |
| `php-tuf/composer-stager` | `v2.1.1` | MIT | Runtime | `composer.lock:4353` |
| `phpowermove/docblock` | `v4.0` | MIT | Runtime | `composer.lock:4428` |
| `phpseclib/phpseclib` | `3.0.60` | MIT | Runtime | `composer.lock:4480` |
| `psr/clock` | `1.0.0` | MIT | Runtime | `composer.lock:4592` |
| `psr/container` | `2.0.2` | MIT | Runtime | `composer.lock:4640` |
| `psr/event-dispatcher` | `1.0.0` | MIT | Runtime | `composer.lock:4694` |
| `psr/http-client` | `1.0.3` | MIT | Runtime | `composer.lock:4745` |
| `psr/http-factory` | `1.1.0` | MIT | Runtime | `composer.lock:4798` |
| `psr/http-message` | `2.0` | MIT | Runtime | `composer.lock:4854` |
| `psr/log` | `3.0.2` | MIT | Runtime | `composer.lock:4908` |
| `psy/psysh` | `v0.12.22` | MIT | Runtime | `composer.lock:4959` |
| `ralouphie/getallheaders` | `3.0.3` | MIT | Runtime | `composer.lock:5038` |
| `revolt/event-loop` | `v1.0.9` | MIT | Runtime | `composer.lock:5083` |
| `robrichards/xmlseclibs` | `4.0.2` | BSD-3-Clause | Runtime | `composer.lock:5156` |
| `sebastian/diff` | `6.0.2` | BSD-3-Clause | Runtime | `composer.lock:5201` |
| `spomky-labs/pki-framework` | `1.6.5` | MIT | Runtime | `composer.lock:5269` |
| `symfony/console` | `v7.4.27` | MIT | Runtime | `composer.lock:5369` |
| `symfony/dependency-injection` | `v7.4.27` | MIT | Runtime | `composer.lock:5468` |
| `symfony/deprecation-contracts` | `v3.8.1` | MIT | Runtime | `composer.lock:5553` |
| `symfony/error-handler` | `v7.4.27` | MIT | Runtime | `composer.lock:5625` |
| `symfony/event-dispatcher` | `v7.4.17` | MIT | Runtime | `composer.lock:5708` |
| `symfony/event-dispatcher-contracts` | `v3.8.1` | MIT | Runtime | `composer.lock:5794` |
| `symfony/filesystem` | `v7.4.27` | MIT | Runtime | `composer.lock:5875` |
| `symfony/finder` | `v7.4.27` | MIT | Runtime | `composer.lock:5946` |
| `symfony/http-foundation` | `v7.4.27` | MIT | Runtime | `composer.lock:6015` |
| `symfony/http-kernel` | `v7.4.27` | MIT | Runtime | `composer.lock:6099` |
| `symfony/mailer` | `v7.4.27` | MIT | Runtime | `composer.lock:6220` |
| `symfony/mime` | `v7.4.27` | MIT | Runtime | `composer.lock:6306` |
| `symfony/polyfill-ctype` | `v1.37.0` | MIT | Runtime | `composer.lock:6396` |
| `symfony/polyfill-iconv` | `v1.43.0` | MIT | Runtime | `composer.lock:6480` |
| `symfony/polyfill-intl-grapheme` | `v1.44.1` | MIT | Runtime | `composer.lock:6565` |
| `symfony/polyfill-intl-idn` | `v1.43.0` | MIT | Runtime | `composer.lock:6648` |
| `symfony/polyfill-intl-normalizer` | `v1.43.0` | MIT | Runtime | `composer.lock:6736` |
| `symfony/polyfill-mbstring` | `v1.44.1` | MIT | Runtime | `composer.lock:6822` |
| `symfony/polyfill-php80` | `v1.43.0` | MIT | Runtime | `composer.lock:6908` |
| `symfony/polyfill-php81` | `v1.38.1` | MIT | Runtime | `composer.lock:6993` |
| `symfony/polyfill-php83` | `v1.44.1` | MIT | Runtime | `composer.lock:7074` |
| `symfony/polyfill-php84` | `v1.43.0` | MIT | Runtime | `composer.lock:7155` |
| `symfony/polyfill-php85` | `v1.44.0` | MIT | Runtime | `composer.lock:7236` |
| `symfony/polyfill-php86` | `v1.44.1` | MIT | Runtime | `composer.lock:7317` |
| `symfony/process` | `v7.4.27` | MIT | Runtime | `composer.lock:7398` |
| `symfony/psr-http-message-bridge` | `v7.4.27` | MIT | Runtime | `composer.lock:7464` |
| `symfony/routing` | `v7.4.27` | MIT | Runtime | `composer.lock:7553` |
| `symfony/runtime` | `v7.4.26` | MIT | Runtime | `composer.lock:7639` |
| `symfony/serializer` | `v7.4.27` | MIT | Runtime | `composer.lock:7725` |
| `symfony/service-contracts` | `v3.8.1` | MIT | Runtime | `composer.lock:7830` |
| `symfony/string` | `v7.4.27` | MIT | Runtime | `composer.lock:7918` |
| `symfony/translation-contracts` | `v3.8.1` | MIT | Runtime | `composer.lock:8010` |
| `symfony/validator` | `v7.4.27` | MIT | Runtime | `composer.lock:8093` |
| `symfony/var-dumper` | `v7.4.26` | MIT | Runtime | `composer.lock:8198` |
| `symfony/var-exporter` | `v7.4.27` | MIT | Runtime | `composer.lock:8286` |
| `symfony/yaml` | `v7.4.27` | MIT | Runtime | `composer.lock:8368` |
| `twig/html-extra` | `v3.31.1` | MIT | Runtime | `composer.lock:8445` |
| `twig/twig` | `v3.32.1` | BSD-3-Clause | Runtime | `composer.lock:8514` |
| `web-token/jwt-library` | `4.2.10` | MIT | Runtime | `composer.lock:8595` |
| `behat/mink` | `v1.13.0` | MIT | Development | `composer.lock:8687` |
| `behat/mink-browserkit-driver` | `v2.3.0` | MIT | Development | `composer.lock:8755` |
| `colinodell/psr-testlogger` | `v1.3.1` | MIT | Development | `composer.lock:8824` |
| `composer/ca-bundle` | `1.6.2` | MIT | Development | `composer.lock:8904` |
| `composer/class-map-generator` | `1.9.1` | MIT | Development | `composer.lock:8977` |
| `composer/composer` | `2.11.4` | MIT | Development | `composer.lock:9047` |
| `composer/metadata-minifier` | `1.0.1` | MIT | Development | `composer.lock:9163` |
| `composer/pcre` | `3.4.0` | MIT | Development | `composer.lock:9229` |
| `composer/spdx-licenses` | `1.6.0` | MIT | Development | `composer.lock:9306` |
| `composer/xdebug-handler` | `3.1.1` | MIT | Development | `composer.lock:9383` |
| `dealerdirect/phpcodesniffer-composer-installer` | `v1.2.1` | MIT | Development | `composer.lock:9446` |
| `doctrine/deprecations` | `1.2.0` | MIT | Development | `composer.lock:9543` |
| `doctrine/instantiator` | `2.2.0` | MIT | Development | `composer.lock:9592` |
| `drupal/coder` | `8.3.31` | GPL-2.0-or-later | Development | `composer.lock:9662` |
| `drupal/core-dev` | `11.4.15` | GPL-2.0-or-later | Development | `composer.lock:9714` |
| `google/protobuf` | `v5.37.0` | BSD-3-Clause | Development | `composer.lock:9775` |
| `lullabot/mink-selenium2-driver` | `v1.7.4` | MIT | Development | `composer.lock:9820` |
| `lullabot/php-webdriver` | `v2.0.7` | Apache-2.0 | Development | `composer.lock:9893` |
| `mglaman/phpstan-drupal` | `2.4.0` | MIT | Development | `composer.lock:9942` |
| `micheh/phpcs-gitlab` | `2.1.0` | BSD-3-Clause | Development | `composer.lock:10045` |
| `mikey179/vfsstream` | `v1.6.12` | BSD-3-Clause | Development | `composer.lock:10099` |
| `myclabs/deep-copy` | `1.14.0` | MIT | Development | `composer.lock:10152` |
| `nyholm/psr7-server` | `1.1.0` | MIT | Development | `composer.lock:10213` |
| `open-telemetry/api` | `1.13.0` | Apache-2.0 | Development | `composer.lock:10280` |
| `open-telemetry/context` | `1.7.0` | Apache-2.0 | Development | `composer.lock:10358` |
| `open-telemetry/exporter-otlp` | `1.7.0` | Apache-2.0 | Development | `composer.lock:10417` |
| `open-telemetry/gen-otlp-protobuf` | `1.11.1` | Apache-2.0 | Development | `composer.lock:10488` |
| `open-telemetry/sdk` | `1.19.0` | Apache-2.0 | Development | `composer.lock:10555` |
| `open-telemetry/sem-conv` | `1.45.1` | Apache-2.0 | Development | `composer.lock:10657` |
| `phar-io/manifest` | `2.0.4` | BSD-3-Clause | Development | `composer.lock:10715` |
| `phar-io/version` | `3.2.1` | BSD-3-Clause | Development | `composer.lock:10783` |
| `php-http/discovery` | `1.21.0` | MIT | Development | `composer.lock:10835` |
| `php-http/guzzle7-adapter` | `1.1.0` | MIT | Development | `composer.lock:10914` |
| `php-http/httplug` | `2.4.1` | MIT | Development | `composer.lock:10974` |
| `php-http/promise` | `1.3.1` | MIT | Development | `composer.lock:11032` |
| `phpdocumentor/reflection-common` | `2.2.1` | MIT | Development | `composer.lock:11085` |
| `phpdocumentor/reflection-docblock` | `6.0.3` | MIT | Development | `composer.lock:11144` |
| `phpdocumentor/type-resolver` | `2.1.0` | MIT | Development | `composer.lock:11210` |
| `phpspec/prophecy` | `v1.27.0` | MIT | Development | `composer.lock:11269` |
| `phpspec/prophecy-phpunit` | `v2.5.0` | MIT | Development | `composer.lock:11341` |
| `phpstan/extension-installer` | `1.4.3` | MIT | Development | `composer.lock:11397` |
| `phpstan/phpdoc-parser` | `2.4.1` | MIT | Development | `composer.lock:11446` |
| `phpstan/phpstan` | `2.3.6` | MIT | Development | `composer.lock:11494` |
| `phpstan/phpstan-deprecation-rules` | `2.0.5` | MIT | Development | `composer.lock:11559` |
| `phpstan/phpstan-phpunit` | `2.1.2` | MIT | Development | `composer.lock:11611` |
| `phpunit/php-code-coverage` | `11.0.12` | BSD-3-Clause | Development | `composer.lock:11670` |
| `phpunit/php-file-iterator` | `5.1.1` | BSD-3-Clause | Development | `composer.lock:11761` |
| `phpunit/php-invoker` | `5.0.1` | BSD-3-Clause | Development | `composer.lock:11835` |
| `phpunit/php-text-template` | `4.0.1` | BSD-3-Clause | Development | `composer.lock:11900` |
| `phpunit/php-timer` | `7.0.1` | BSD-3-Clause | Development | `composer.lock:11961` |
| `phpunit/phpunit` | `11.5.58` | BSD-3-Clause | Development | `composer.lock:12022` |
| `ramsey/collection` | `2.1.1` | MIT | Development | `composer.lock:12117` |
| `ramsey/uuid` | `4.10.0` | MIT | Development | `composer.lock:12194` |
| `react/promise` | `v3.3.0` | MIT | Development | `composer.lock:12272` |
| `sebastian/cli-parser` | `3.0.2` | BSD-3-Clause | Development | `composer.lock:12346` |
| `sebastian/code-unit` | `3.0.3` | BSD-3-Clause | Development | `composer.lock:12404` |
| `sebastian/code-unit-reverse-lookup` | `4.0.1` | BSD-3-Clause | Development | `composer.lock:12462` |
| `sebastian/comparator` | `6.3.3` | BSD-3-Clause | Development | `composer.lock:12519` |
| `sebastian/complexity` | `4.0.1` | BSD-3-Clause | Development | `composer.lock:12612` |
| `sebastian/environment` | `7.2.1` | BSD-3-Clause | Development | `composer.lock:12671` |
| `sebastian/exporter` | `6.3.2` | BSD-3-Clause | Development | `composer.lock:12748` |
| `sebastian/global-state` | `7.0.2` | BSD-3-Clause | Development | `composer.lock:12839` |
| `sebastian/lines-of-code` | `3.0.1` | BSD-3-Clause | Development | `composer.lock:12902` |
| `sebastian/object-enumerator` | `6.0.1` | BSD-3-Clause | Development | `composer.lock:12961` |
| `sebastian/object-reflector` | `4.0.1` | BSD-3-Clause | Development | `composer.lock:13020` |
| `sebastian/recursion-context` | `6.0.3` | BSD-3-Clause | Development | `composer.lock:13077` |
| `sebastian/type` | `5.1.3` | BSD-3-Clause | Development | `composer.lock:13154` |
| `sebastian/version` | `5.0.2` | BSD-3-Clause | Development | `composer.lock:13224` |
| `seld/jsonlint` | `1.12.4` | MIT | Development | `composer.lock:13279` |
| `seld/phar-utils` | `1.2.3` | MIT | Development | `composer.lock:13340` |
| `seld/signal-handler` | `2.0.2` | MIT | Development | `composer.lock:13389` |
| `sirbrillig/phpcs-variable-analysis` | `v2.13.0` | BSD-2-Clause | Development | `composer.lock:13451` |
| `slevomat/coding-standard` | `8.22.1` | MIT | Development | `composer.lock:13508` |
| `squizlabs/php_codesniffer` | `3.13.6` | BSD-3-Clause | Development | `composer.lock:13574` |
| `staabm/side-effects-detector` | `1.0.5` | MIT | Development | `composer.lock:13654` |
| `symfony/browser-kit` | `v7.4.27` | MIT | Development | `composer.lock:13707` |
| `symfony/css-selector` | `v7.4.26` | MIT | Development | `composer.lock:13785` |
| `symfony/dom-crawler` | `v7.4.27` | MIT | Development | `composer.lock:13855` |
| `symfony/lock` | `v7.4.26` | MIT | Development | `composer.lock:13928` |
| `symfony/polyfill-php73` | `v1.37.0` | MIT | Development | `composer.lock:14012` |
| `tbachert/spi` | `v1.0.5` | Apache-2.0 | Development | `composer.lock:14093` |
| `theseer/tokenizer` | `1.3.1` | BSD-3-Clause | Development | `composer.lock:14146` |
| `webflo/drupal-finder` | `1.3.1` | GPL-2.0-or-later | Development | `composer.lock:14197` |
| `webmozart/assert` | `2.6.0` | MIT | Development | `composer.lock:14244` |

</details>
