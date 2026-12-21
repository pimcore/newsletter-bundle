#### v1.2.1
- [Security] Newsletter sending actions now check document permissions: `send-test` and `get-send-status` require `view`, `send` and `stop-send` require `publish` on the newsletter document.
- [Security] Using a custom report as address source (`calculate`, `send-test`, `send`) and `get-available-reports` now require the `reports` permission and only allow reports shared with the current user (admin, shared globally, or shared with the user or one of their roles).
- [Security] Newsletter subscription tokens are now generated with a cryptographically secure random salt (`random_bytes()`) and compared in constant time. Tokens stored before this release stay valid.

#### v1.2.0
- Bumped minimum requirement of `doctrine/dbal` to `3.6`
- Deprecated constant `Connection::PARAM_STR_ARRAY` usages replaced with `ArrayParameterType::STRING`
- 
#### v1.1.0
- Bumped minimum requirement of `admin-ui-classic-bundle` to `1.1`
