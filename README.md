# Facebook Login

Optional SymSvel App authentication provider. Work in progress: isolated protocol, temporary authorizations and internal identity persistence only, not installable for production. Native Settings are wired in the draft; no public endpoints, sessions or account lifecycle integration.

See [architecture](docs/adr/0001-facebook-login.md) and [developer guide](docs/dev/index.md).

License: MIT.

The OAuth transport is a private standalone Symfony HTTP client; direct HTTPS egress is required. No shared profiler or logger is wired to it.
