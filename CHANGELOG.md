#### v2.3.1
- [Security] Newsletter subscription tokens are now generated with a cryptographically secure random salt (`random_bytes()`) and compared in constant time. Tokens stored before this release stay valid.
- [Security] Newsletter sending actions now check document permissions: `send-test` and `get-send-status` require `view`, `send` and `stop-send` require `publish` on the newsletter document.
- [Security] Using a custom report as address source (`calculate`, `send-test`, `send`) and `get-available-reports` now require the `reports` permission and only allow reports the current user may use under the custom reports bundle's rule (admin, `reports_config` permission, shared globally, or shared with the user or one of their roles).

#### v1.2.0
- Bumped minimum requirement of `doctrine/dbal` to `3.6`
- Deprecated constant `Connection::PARAM_STR_ARRAY` usages replaced with `ArrayParameterType::STRING`
- 
#### v1.1.0
- Bumped minimum requirement of `admin-ui-classic-bundle` to `1.1`
