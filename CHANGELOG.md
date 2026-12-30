# Changelog

Changes of the open edition. Earlier releases were not published.

## 0.22.1 (2026-12-30)

### Bug Fixes

* **docgen:** install current Alpine security updates in the image
* **security:** run Mailpit 1.35.1 in the self-host package and the deploy examples

### Documentation

* **docgen:** name the package access the image build needs

## 0.22.0 (2026-12-29)

### Features

* confirm a contact address other than the account's own by link
* **docgen:** turn line feeds into line breaks in generated Word files
* list status changes and corrections of a case without values

### Bug Fixes

* **security:** update email-validator to 4.0.7 and html5 to 2.13.1

## 0.21.1 (2026-12-28)

Maintenance release without changes to this component.

## 0.21.0 (2026-12-27)

### Features

* **docgen:** deliver notices as accessible PDF/UA-1 when veraPDF confirms it
* **docgen:** use real headings and table header rows in generated letters

### Bug Fixes

* **application:** send mail about protected cases to the applicant
* **application:** tell staff lists when the applicant address is protected
* **casework:** name the protected address in the list contract and cover cases without a form version
* **casework:** report a protected applicant address only when one was given
* **docgen:** fall back to plain PDF/A-2b when the PDF/UA-1 attempt fails or takes too long
* **docgen:** keep finalize callable without a title
* **docgen:** log a failed PDF/UA-1 attempt and keep every part of the document
* **docgen:** require Gotenberg 9 in the stack tool and finish the renamed fields
* **notification:** match the mail button to the link in the text and drop empty person lines
* **schema:** verify the check digits of an IBAN
* **selfhost:** let the postcode rule of the demo form speak for itself

## 0.20.2 (2026-12-26)

Maintenance release without changes to this component.

## 0.20.1 (2026-12-26)

### Bug Fixes

* **auth:** decouple account erasure from the demo module
* **deps:** update twig, phpseclib and pki-framework for security advisories

## 0.20.0 (2026-12-20)

### Features

* **workspaces:** persist event navigation mode per municipality
* **workspaces:** report which optional casework functions are installed

### Bug Fixes

* **api:** answer unknown staff addresses with 404 instead of 401
* **api:** answer unknown staff methods with 405 instead of 401
* **security:** update PHP base image to 8.4.29

## 0.19.6 (2026-12-18)

Maintenance release without changes to this component.

## 0.19.5 (2026-12-18)

Maintenance release without changes to this component.

## 0.19.4 (2026-12-17)

Maintenance release without changes to this component.

## 0.19.3 (2026-12-17)

### Bug Fixes

* **application:** accept sensitive split name fields and align housing seed

## 0.19.2 (2026-12-17)

### Bug Fixes

* **security:** drupal core 11.4.15 (SA-CORE-2026-020)
* **security:** guzzle 7.19.1 (GHSA-jxpx-53gf-mvvw)
* **security:** pin dev tools for the 11.4.15 update, JSON:API no longer lists omitted includes

## 0.19.1 (2026-12-15)

### Bug Fixes

* refresh Drupal services per image revision and disable remote cron checks

## 0.19.0 (2026-12-15)

Maintenance release without changes to this component.

## 0.18.0 (2026-12-15)

The version number follows the joint release; this release adds no new features to the open edition.

### Bug Fixes

* update composer/installers to 2.4.0 for PKSA-34nn-8jjm-w4x3

## 0.17.0 (2026-12-12)

The version number follows the joint release; this release adds no new features to the open edition.

### Bug Fixes

* **application:** enforce form schema rules on new and changed answers
* **application:** preserve dispatch retry semantics across Guzzle versions
* **application:** validate canonical answers and verified proof assignments
* **drupal:** prevent orphan cleanup starvation and migrate requirements checks
* **files:** complete deferred deletion cleanup
* **files:** defer attachment deletions until root commit
* **files:** defer delivery archive deletions until commit
* **notification:** send submission mail after commit and reject unreadable replays
* **retention:** cap confirmation links and reserve expired applications before deletion
* **schema:** mark server-computed fields as optional in public forms
* **sso:** pass the test clock in the expected constructor position

### Refactoring

* **delivery:** support jwt-library 4.3 alongside 4.2
* **entities:** read original applications through the entity API
* **hooks:** declare presave and mail ordering with Drupal attributes
* **requirements:** use Drupal severity enums
* **tests:** migrate PHPUnit metadata and isolate Drupal tests
* **tests:** remove redundant reflection accessibility calls
* **tests:** replace deprecated Drupal and PHPUnit test helpers

### Documentation

* **drupal:** track finalizer and module weight migrations for Drupal 13

## 0.16.0 (2026-12-11)

### Features

* **links:** single-jurisdiction mode for frontend links, mails and organisation slugs

## 0.15.0 (2026-12-10)

Maintenance release without changes to this component.

## 0.14.0 (2026-12-10)

### Features

* add jurisdiction fonts and favicons

### Bug Fixes

* complete the jurisdiction branding API contract
* **deps:** update guzzle for security advisories
* handle missing jurisdiction font files

## 0.13.7 (2026-12-10)

### Features

* **deploy:** run client instances on compose with shared services

### Bug Fixes

* **deps:** resolve Composer and SAML security advisories

## 0.13.6 (2026-12-09)

Maintenance release without changes to this component.

## 0.13.5 (2026-12-08)

### Bug Fixes

* **delivery:** keep a sanitized FIT-Connect problem summary in the delivery log
* **delivery:** send fresh FIT-Connect attachment ids for every submission

## 0.13.4 (2026-12-07)

### Bug Fixes

* **security:** pin current PDF service images and rebuild the RAG images with Debian updates

## 0.13.3 (2026-12-07)

### Features

* **deploy:** wire NUXT_PUBLIC_ROBOTS_NOINDEX switch with demo default true (#269)

### Bug Fixes

* **deps:** update spomky-labs/pki-framework to 1.6.4
* **selfhost:** ship standard dog tax form alongside FIM reduction variant (#274)

### Documentation

* **selfhost:** update golden master baseline docs to five forms and polish checks (#274)

## 0.13.2 (2026-12-06)

### Bug Fixes

* **delivery:** verify complete document sets before reply acks (#277)

## 0.13.1 (2026-12-06)

### Bug Fixes

* **security:** keep machine accounts out of mail login and bound open uploads, quarantine cleanup and claims

## 0.13.0 (2026-12-05)

### Features

* **files:** encrypt private case files at rest

## 0.12.1 (2026-12-05)

### Bug Fixes

* **delivery:** log the class and location of unexpected FIT-Connect package failures
* **deploy:** drain socket workers, keep the rehearsal on TCP and refuse images without socket support
* **deps:** update web-token/jwt-library to 4.2.10 for three JWE advisories

## 0.12.0 (2026-12-04)

### Features

* **api:** expose the submitted form and case origin to staff
* **api:** return the rollback preview details to staff
* **api:** return the status dialog texts in the staff workflow read

### Bug Fixes

* **api:** keep the submitted form honest and free of sensitive defaults
* **api:** match the legacy case detail for status names, missing form revisions and reveal rights
* **api:** present every status reference with the same fields
* **delivery:** classify occurrence_condition_invalid as permanent

## 0.11.0 (2026-12-01)

### Features

* **api:** add author role and stored filename to staff messages
* **api:** add idempotency keys for creating staff requests
* **api:** add staff assignment and delegation
* **api:** add staff data corrections and their history
* **api:** add staff messages, internal notes and message attachments
* **api:** add staff status transitions, rollback, repair and deadline
* **api:** add the shared staff access gate with a fixed error order
* **api:** add the staff version token checked under the save lock
* **api:** extend the staff detail and add the workflow read
* **api:** filter and sort the staff list by deadline
* **api:** include the version token in staff list rows
* **api:** mark fallback reference numbers in staff responses
* **api:** return assignment picker data and notification receipts
* **audit:** record how staff signed in for each case change

### Bug Fixes

* **api:** allow staff data corrections when the case form is archived
* **api:** build the staff access check without the user module service
* **api:** enforce staff write limits in Drupal instead of only in the proxy
* **api:** name the refused field in staff data corrections
* **security:** keep internal notes and their files staff-only

## 0.10.0 (2026-11-30)

Maintenance release without changes to this component.

## 0.9.0 (2026-11-29)

### Features

* **api:** publish form conditions across sections, validation patterns and effective file limits

### Bug Fixes

* **api:** keep escaped slashes in validation patterns and ship the refreshed v1 contract fixture in the open source edition

## 0.8.0 (2026-11-26)

### Features

* **sso:** correlate SAML callbacks

### Bug Fixes

* report insufficient SSO assurance in browser redirects
* restrict legacy delivery to submission attachments
* **security:** block Drupal installer and maintenance scripts in nginx
* **security:** update Drupal core to 11.4.14 for SA-CORE-2026-019
* **security:** update Symfony to 7.4.24
* **sso:** harden SAML login starts
* **sso:** remove production mock and return error codes
* **sso:** restrict insufficient assurance to ranked levels

### Documentation

* **selfhost:** describe BundID through the UI pass-through
* **selfhost:** point the BundID note to the paragraph above
* **selfhost:** publish only the user interface and name the BundID exception

## 0.7.3 (2026-11-24)

### Documentation

* **selfhost:** drop the docker network prune hint again
* **selfhost:** start the README with git clone of the open repository
* **selfhost:** suggest docker network prune before fixed subnets

## 0.7.2 (2026-11-24)

Maintenance release without changes to this component.

## 0.7.1 (2026-11-24)

### Bug Fixes

* **deps:** update twig to 3.31.1 for 10 advisories
