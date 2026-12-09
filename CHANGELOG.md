# Changelog

Changes of the open edition. Earlier releases were not published.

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
