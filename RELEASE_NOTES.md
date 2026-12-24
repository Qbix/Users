# Users release notes

## Changes made for the Calendars app (December 2026)

These changes sit on top of upstream commit `53f0df0`.

### Added

- `Q.ensure.loaders['Q.Users.Eyes']`, next to the one for `Q.Users.Faces`, so `Q.ensure('Q.Users.Eyes', fn)` loads `js/Eyes.js`.
- `Users_Vote::cast($userId, $forType, $forId, $value, $options)` casts a vote or changes the one the user already cast for the same `(forType, forId)`. The returned vote answers `get('existed')` and `get('previous')`. Sending the same value again changes nothing.

### Changed

- A second vote replaces the first. The `Users/vote` POST handler ignored a vote for something the user had already voted for. It now calls `Users_Vote::cast()` and returns `previous` next to `retrieved`.

### Fixed

- `Users_ExternalFrom.newRow` in node loads the platform adapter when nothing has required it yet. The Telegram plugin's `Users_ExternalFrom_Telegram` was never loaded in the node server, so `row.pushNotification` was not a function and a message to a person who connected Telegram went nowhere.
- `Users.Eyes` threw a `ReferenceError` as soon as it was given a media stream (a stray `p` after `that.mediaStream = mediaStream;`), and its gaze listener read `Q.that.state` where it meant `that.state`, so the enter and leave events never fired the way they were meant to.
- `Users_Vote::beforeSave()` took the vote's key from `$modifiedFields`, which on an update holds only the fields that changed, and treated a save as an update only when `weight` was among them. Changing only the `value` of a vote therefore added it to the total again. The key now comes from the row, any existing row is an update, and the old value and weight come out of the total before the new ones go in, so the vote count stays and the average moves by the difference.
