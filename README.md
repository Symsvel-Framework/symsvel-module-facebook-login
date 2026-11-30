# Facebook Login

Optional SymSvel App authentication provider. Work in progress: isolated protocol and temporary authorization storage only, not installable for production. No public endpoints, sessions, settings integration or account persistence.

See [architecture](docs/adr/0001-facebook-login.md) and [developer guide](docs/dev/index.md).

License: MIT.

The OAuth transport is a private standalone Symfony HTTP client; direct HTTPS egress is required. No shared profiler or logger is wired to it.
