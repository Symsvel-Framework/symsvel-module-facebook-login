# Facebook Login

Optional SymSvel App authentication provider. Work in progress: isolated protocol, temporary authorizations and internal identity persistence only, not installable for production. Native Settings are wired in the draft; no public endpoints, sessions or account lifecycle integration.

See [architecture](docs/adr/0001-facebook-login.md) and [developer guide](docs/dev/index.md).

License: MIT.

The OAuth transport is a private standalone Symfony HTTP client; direct HTTPS egress is required. No shared profiler or logger is wired to it.

## Promotion stable décembre 2026 / December 2026 stable promotion

FR : les contraintes Composer stables minimales de cette promotion sont : `module-settings: ^1.0.3`, `module-auth: ^1.2`, `module-users: ^1.2`, `module-two-factor: ^1.0.3`, `module-mails: ^1.1`, `module-documents: ^1.0`. Aucun contournement de stabilité : la CI doit résoudre les tags réels avant merge. Le canal dev est inchangé.

EN: the minimum stable Composer constraints for this promotion are listed above. CI must resolve actual tags before merge; no stability bypass. The development channel is unchanged.
