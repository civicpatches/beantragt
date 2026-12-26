# Public v1 contract fixture

`beantragt-backend-v1.public.yaml` is the prepared public edition of the v1 OpenAPI contract, exactly as the documentation site publishes it (`publicContract()` in `scripts/public-edition/prepare.mjs` of the documentation repository). `PublicFormContractFixtureKernelTest` validates real controller responses against it. Do not edit it by hand.

Source: documentation repository, branch `docs/api-contract-v1`, commit `2bc37b141be3fd3b797e351fe60ce1a26b942b38`, `public/openapi/beantragt-backend-v1.openapi.yaml` with sha256 `a155fb519cef52893b81f990c62b4e98a255a53ea8d700dc5f0ad2a537659638`.

The staff version change adds the required `version` property to `StaffApplicationDetailMetaV1` before running the generator. The patched source has sha256 `b69a72e975327a06cb1e6afefe83a468eb96ad047fcf17a47fcf7354cfe282d0`.

The computed field change also adds the optional `computed: true` marker to `PublicFormFieldV1` and requires `required: false` when present. The source with both changes has sha256 `4d897e4b4a8a9f5bd4851b8a8e0f85e24643039b0ab0780474a8e3a5fa95c99c`.

Refresh it whenever the contract changes. Run from the root of a clean checkout of the documentation repository, then update the commit and hash above:

```sh
node --input-type=module -e "import { readFileSync, writeFileSync } from 'node:fs'; import { publicContract } from './scripts/public-edition/prepare.mjs'; writeFileSync(process.argv[1], publicContract(readFileSync('public/openapi/beantragt-backend-v1.openapi.yaml', 'utf8')))" <backend>/web/modules/custom/beantragt_application/tests/fixtures/openapi/beantragt-backend-v1.public.yaml
```

The test parses the YAML with symfony/yaml. It reads unquoted dates in `example` values as timestamps, which validation ignores.
