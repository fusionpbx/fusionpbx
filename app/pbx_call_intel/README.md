# Call Intelligence (`pbx_call_intel`)

AI call transcription, scoring, tone, sentiment, topics, review queue and alerts for FusionPBX.

## What is included

- `calls.php`, `call.php`, `review.php`, `reports.php`, `alerts.php`, `questionnaire.php`,
  `settings.php`, `voice_profiles.php`, `audit.php` — the FusionPBX web pages.
- `resources/sql/001_create.sql` … `015_understanding.sql` — the module's own `v_pbx_ci_*` tables,
  permissions, menus and defaults (PostgreSQL, idempotent).
- `resources/worker/` — the Python worker that discovers new recordings in `v_xml_cdr`, copies and
  analyses audio, calls the configured AI provider and writes scores/insights.
- `resources/deploy/` — example systemd units and the root-only API-key setter helper.
- `resources/tests/` — worker unit tests.

## Requirements

- FusionPBX with PostgreSQL and FreeSWITCH.
- Python 3.10+ with `psycopg2-binary`, `requests`, `jsonschema`, `numpy`, `scipy`.
- `ffmpeg` for audio conversion and channel analysis.
- An OpenRouter API key (or another adapter; see `resources/worker/providers/openrouter.py`).

## Installation

1. Copy the `pbx_call_intel` directory into FusionPBX's `app/` directory.
2. Apply the SQL files in `resources/sql/` in order as the FusionPBX database user.
3. Copy `resources/worker/` to `/opt/pbx_call_intel`, create a virtual environment and install the
   packages in `resources/worker/requirements.txt`.
4. Store `OPENROUTER_API_KEY` in `/etc/pbx_call_intel/openrouter.env` (root only, mode 600), or use
   `resources/deploy/pbx-ci-setkey` with the sudoers rule from `resources/deploy/`.
5. Install `resources/deploy/pbx-ci-worker.service` (adjust paths if needed) and start it.
6. Open **AI Call Analysis** in FusionPBX under Status. Review the questionnaire and settings before
   enabling the worker.

## Recording notes

- The worker discovers calls from `v_xml_cdr` that point to a recording file.
- Outbound recording is normally configured on the outbound route. For inbound calls, add a
  dedicated inbound dialplan in the domain context that sets `record_path`, `record_name` and
  `execute_on_answer=record_session` when `call_direction=inbound` and no recording is set yet.
  Keep recording enabled on the PBX before expecting inbound calls in the app.
- Internal numbers (staff-to-staff calls) can be listed in Settings so they are not scored.
- Calls shorter than 60 seconds are skipped.

## Screenshots (example data)

All names, numbers, ticket references and domains in these screenshots are fictional placeholders.

| Calls list | Call detail and scorecard |
|---|---|
| ![Calls list](docs/screenshots/calls.png) | ![Call detail](docs/screenshots/call.png) |

| Speaker-labelled transcript | Reports and trends |
|---|---|
| ![Transcript](docs/screenshots/transcript.png) | ![Reports](docs/screenshots/reports.png) |

| Review queue | Scoring questionnaire |
|---|---|
| ![Review queue](docs/screenshots/review.png) | ![Questionnaire](docs/screenshots/questionnaire.png) |
