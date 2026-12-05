# Changelog

## [0.5.1](https://github.com/winuxio/winux-cli/compare/v0.5.0...v0.5.1) (2026-12-05)


### Bug Fixes

* try `laravel new` again when a download fails on the network ([#43](https://github.com/winuxio/winux-cli/issues/43)) ([e12e35a](https://github.com/winuxio/winux-cli/commit/e12e35a08ca3e90afbca8fb8f9775a82d3672e5c))

## [0.5.0](https://github.com/winuxio/winux-cli/compare/v0.4.0...v0.5.0) (2026-12-05)


### Features

* create, import and delete Laravel for Go projects ([#41](https://github.com/winuxio/winux-cli/issues/41)) ([bb0d62c](https://github.com/winuxio/winux-cli/commit/bb0d62c0180109622c9db6367bd7a3b3ae3fc536))
* follow Laravel for Go's dev server output ([#38](https://github.com/winuxio/winux-cli/issues/38)) ([bfb9cd0](https://github.com/winuxio/winux-cli/commit/bfb9cd0d105aa3acaea325ec22b0ce488ed4d84e))
* Go toolchain checks and installs for Laravel for Go ([#40](https://github.com/winuxio/winux-cli/issues/40)) ([c7f6bfa](https://github.com/winuxio/winux-cli/commit/c7f6bfa2d71755c38c1cdc064f75b4f441e32e4a))
* Laravel for Go app class ([#39](https://github.com/winuxio/winux-cli/issues/39)) ([f422c4d](https://github.com/winuxio/winux-cli/commit/f422c4d830d96e2fb166932bc710cfe974258552))

## [0.4.0](https://github.com/winuxio/winux-cli/compare/v0.3.7...v0.4.0) (2026-12-01)


### Features

* create and configure Laravel for Rust apps ([#33](https://github.com/winuxio/winux-cli/issues/33)) ([ce43142](https://github.com/winuxio/winux-cli/commit/ce431427d6add32826cd7f9efb3a97899c3262f5))
* create, import and delete Laravel for Rust projects ([#37](https://github.com/winuxio/winux-cli/issues/37)) ([9add7f6](https://github.com/winuxio/winux-cli/commit/9add7f61ea2b383dba772054fa738dba990a6876))
* forwarding sites and background processes for app servers ([#34](https://github.com/winuxio/winux-cli/issues/34)) ([cf8bfb8](https://github.com/winuxio/winux-cli/commit/cf8bfb8c71de80978b077b83e5be767672c151e1))
* Laravel for Rust toolchain checks and Valkey ([#36](https://github.com/winuxio/winux-cli/issues/36)) ([c714e98](https://github.com/winuxio/winux-cli/commit/c714e98f18e3a837d7627561c5feeab8162af692))

## [0.3.7](https://github.com/winuxio/winux-cli/compare/v0.3.6...v0.3.7) (2026-10-30)


### Features

* wire Passport, Sanctum, Reverb and Socialment into the app ([#30](https://github.com/winuxio/winux-cli/issues/30)) ([ddc7904](https://github.com/winuxio/winux-cli/commit/ddc7904823130873b28b6df4593da803b13a59eb))


### Documentation

* say what happens when package wiring can't edit a file ([#32](https://github.com/winuxio/winux-cli/issues/32)) ([ede6fe6](https://github.com/winuxio/winux-cli/commit/ede6fe6f2f373e2c9d05a953715cc544831cd98c))

## [0.3.6](https://github.com/winuxio/winux-cli/compare/v0.3.5...v0.3.6) (2026-10-30)


### Bug Fixes

* accept . and paths at the project name prompt ([#28](https://github.com/winuxio/winux-cli/issues/28)) ([6ac88b0](https://github.com/winuxio/winux-cli/commit/6ac88b0fe0c1075e330de13eb5b0548539c3734d))

## [0.3.5](https://github.com/winuxio/winux-cli/compare/v0.3.4...v0.3.5) (2026-10-30)


### Bug Fixes

* detect passwordless sudo correctly and create projects in place ([#26](https://github.com/winuxio/winux-cli/issues/26)) ([c8ead90](https://github.com/winuxio/winux-cli/commit/c8ead904ad885affd72da1cb11c2c7c7af97fade))

## [0.3.4](https://github.com/winuxio/winux-cli/compare/v0.3.3...v0.3.4) (2026-10-29)


### Features

* create, import and delete projects without a password ([#25](https://github.com/winuxio/winux-cli/issues/25)) ([86c03ea](https://github.com/winuxio/winux-cli/commit/86c03eaee851dbd38daa08a934bc1a526145cc3d))
* offer Boost and 14 more packages in project:create ([#23](https://github.com/winuxio/winux-cli/issues/23)) ([dfc67bc](https://github.com/winuxio/winux-cli/commit/dfc67bc362bec9b3d4ddd242864d977183f62839))

## [0.3.3](https://github.com/winuxio/winux-cli/compare/v0.3.2...v0.3.3) (2026-10-29)


### Features

* create a project in a directory that already has files ([#21](https://github.com/winuxio/winux-cli/issues/21)) ([6c8583c](https://github.com/winuxio/winux-cli/commit/6c8583c80bdb63f40864ff29b93dc85f3ec87627))

## [0.3.2](https://github.com/winuxio/winux-cli/compare/v0.3.1...v0.3.2) (2026-10-29)


### Features

* let project:import take . or a path, defaulting to the current directory ([#19](https://github.com/winuxio/winux-cli/issues/19)) ([989136b](https://github.com/winuxio/winux-cli/commit/989136bc3cd7c955cb2b321cfdfa88afbbe8b21e))

## [0.3.1](https://github.com/winuxio/winux-cli/compare/v0.3.0...v0.3.1) (2026-10-29)


### Features

* color the doctor's check marks green and red ([#17](https://github.com/winuxio/winux-cli/issues/17)) ([4ef3dee](https://github.com/winuxio/winux-cli/commit/4ef3dee262797450a60471c43a226078235c176f))


### Bug Fixes

* show the remove-old-winux prompt in install.sh ([#16](https://github.com/winuxio/winux-cli/issues/16)) ([4451d7c](https://github.com/winuxio/winux-cli/commit/4451d7cab7db621e57e1c179199b9d61de5f2ea1))

## [0.3.0](https://github.com/winuxio/winux-cli/compare/v0.2.0...v0.3.0) (2026-10-29)


### Features

* add site:permissions to hand a site's files back to you ([d772733](https://github.com/winuxio/winux-cli/commit/d77273308bfcd0147c78783c4b3e6cfe11c38441))


### Bug Fixes

* check postgres cluster status with pg_lsclusters without systemd ([2d16eda](https://github.com/winuxio/winux-cli/commit/2d16eda9dae6f6b04be6aae65f757f3b5ff69e30))
* clean errors instead of crashes and silent failures in smaller commands ([c493b2c](https://github.com/winuxio/winux-cli/commit/c493b2c83bee7ca01c37b143419c1038103819ef))
* harden releases, install.sh and self-update ([#13](https://github.com/winuxio/winux-cli/issues/13)) ([469cf6d](https://github.com/winuxio/winux-cli/commit/469cf6d147b65d5c56f67d0e72c9598b1e1a3408))
* keep the drop-database warning visible in project:delete ([f77ea79](https://github.com/winuxio/winux-cli/commit/f77ea792b2c66d3167f751388511366b7a67dd18))
* make project:create scriptable, finish imports, and guard site:php ([46ae63f](https://github.com/winuxio/winux-cli/commit/46ae63f40f0eb47405b3dec6c968a69d32fed486))
* run nginx and PHP-FPM as the winux user, and make setup work without Windows ([207c5bb](https://github.com/winuxio/winux-cli/commit/207c5bbd8434929fc018349093ba4fd8dee62454))
* validate project names and protect databases and nginx on create, import and delete ([#12](https://github.com/winuxio/winux-cli/issues/12)) ([0d409fb](https://github.com/winuxio/winux-cli/commit/0d409fb6f1d09552df75553627160c70ce6d21c2))

## [0.2.0](https://github.com/winuxio/winux-cli/compare/v0.1.1...v0.2.0) (2026-10-29)


### ⚠ BREAKING CHANGES

* modernize winux for current PHP, Postgres and mkcert, with automated releases ([#8](https://github.com/winuxio/winux-cli/issues/8))

### Features

* modernize winux for current PHP, Postgres and mkcert, with automated releases ([#8](https://github.com/winuxio/winux-cli/issues/8)) ([0bb94cf](https://github.com/winuxio/winux-cli/commit/0bb94cf02e6c5361315c9c6f5629bf0015072447))
