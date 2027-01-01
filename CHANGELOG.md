# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project
adheres to [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [1.1.0] - 2027-01-01

### Changed
- **The board calls are a controller of the panel's API.** The pack mounted its
  own routes, `/api/admin/boards/{board}/{snapshot,batches,poll,presence}`,
  beside the panel's API, so they were missing from its OpenAPI document and ran a
  stack of the pack's making. It now hands the panel a `board_sync` controller
  through `ProvidesApi` (core 1.85): `POST /api/admin/board_sync/{snapshot,batches,poll,presence}`.
  The board is named by `board` in the body, which the layout's new `params`
  (core 1.89) add to every request. The calls are in the panel's document with
  what each reads, and `api:lint` checks them. The panel's request limit is
  still dropped for them and `admin-board.throttle` still counts apart; demo
  mode's `blocked` patterns can now name them (`board_sync.batches`).
- `BoardLayout::endpoint()` takes no board and returns `/board_sync`;
  `BoardLayout::props()` has a `params` prop, `{ board: id }`. The pack requires
  core `^1.89`.

### Removed
- **The routes `POST /api/admin/boards/{board}/{snapshot,batches,poll,presence}`**,
  with `BoardRoutes` and `RunPanelApiMiddleware`. A client that called them
  calls `POST /api/admin/board_sync/{action}` with `board` in the body. The
  layout and the widget do it themselves.

## [1.0.1] - 2026-11-01

### Fixed
- **The board routes no longer spend the panel's request limit.** A board
  open in a tab reports the cursor up to ten times a second and polls; with
  the panel's `admin.api.throttle` (240 a minute per user, shared by the
  whole panel) that left the rest of the panel answering 429 within a
  minute. The board routes now drop the panel's limit and take their own,
  `admin-board.throttle` (`'1800,1'` by default, counted apart; null turns
  it off).

## [1.0.0] - 2026-11-01

### Added
- **Boards**: tables `admin_boards` (the snapshot, the number of the last
  batch, the lock, an optional owner record) and `admin_board_batches` (the log
  of recent batches, trimmed to `admin-board.keep`).
- **The board server**: a PHP port of `BoardServer` and `applyOps` of
  `@dskripchenko/board` — batches ordered under the board's row lock, resends
  answered with their number, 500 operations per batch and 10 000 objects per
  board, a locked board keeping only `meta` operations. Checked against
  fixtures recorded from the reference implementation.
- **The board API** of the panel: `POST {api}/boards/{id}/snapshot`, `batches`,
  `poll` (410 when the client is behind the log) and `presence` (30 s, in the
  cache), behind the panel's session, CSRF, authentication and API middleware.
- **Permissions** `admin.boards.view` and `admin.boards.edit`, and
  `BoardAccess::authorizeUsing()` / `scopeUsing()` for per-board access.
- **Panel**: the Boards resource, the board page, `HasBoard` for any model,
  `BoardWidget` for dashboards, `BoardLayout::for()` — the core's
  `Layout::board()` when it ships, a `board` layout of the same props until then.
- **Realtime** (optional, `dskripchenko/laravel-realtime`): `batch` and
  `presence` events on the private channel `admin-board.{id}`, authorized by
  the view check.
