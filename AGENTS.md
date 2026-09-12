# Repository Guidelines

## Project Structure & Module Organization

This repository contains a Laravel 13 HRMS and a standalone Python timesheet client. Core PHP code lives in `app/` (controllers, models, and services), HTTP/API routes in `routes/`, Blade templates and Vite assets in `resources/`, and schema/data setup in `database/{migrations,factories,seeders}`. Laravel tests are split between `tests/Feature` and `tests/Unit`. The desktop client is under `timesheet_desktop/`, with package code in `src/timesheet_desktop` and tests in `tests/`. Product specifications and module-specific agent notes are in `docs/`; consult the relevant `docs/AGENTS_*_module.md` before changing a documented module.

## Build, Test, and Development Commands

- `composer setup`: install dependencies, create `.env`, generate the app key, migrate, and build frontend assets.
- `composer dev`: run the Laravel server, queue listener, log viewer, and Vite watcher together.
- `composer test`: clear cached configuration and run the PHPUnit suite.
- `./vendor/bin/pint`: format PHP using Laravel Pint.
- `npm run build`: create production frontend assets; use `npm run dev` for Vite development mode.
- `cd timesheet_desktop && python -m timesheet_desktop`: launch the desktop client.
- `cd timesheet_desktop && python -B -m unittest discover -s tests`: run desktop tests.

## Coding Style & Naming Conventions

Follow `.editorconfig`: UTF-8, LF endings, four-space indentation (two spaces for YAML), final newlines, and no trailing whitespace. Use PSR-4 namespaces and Laravel conventions: singular PascalCase models (`EmployeeLoan`), PascalCase controllers ending in `Controller`, camelCase methods, and snake_case migration/database identifiers. Name Blade views with lowercase kebab-case where needed. Python modules and functions use snake_case; classes use PascalCase. Keep controllers focused and place reusable domain logic in `app/Services`.

## Testing Guidelines

Use PHPUnit 12 for Laravel and standard-library `unittest` for the desktop client. Add behavior and HTTP/database coverage to `tests/Feature`; reserve `tests/Unit` for isolated logic. Name PHP tests `*Test.php`, Python tests `test_*.py`, and test methods after observable behavior. Tests use an in-memory SQLite database; do not depend on production services or credentials. Run the relevant focused test while developing, then the full suite before submitting.

## Commit & Pull Request Guidelines

Recent history favors concise, imperative subjects, often Conventional Commit style (for example, `feat: Add employee deletion functionality`). Keep each commit scoped to one change. Pull requests should explain the user-visible outcome, list migrations or configuration changes, link related issues, and report tests run. Include screenshots for Blade/UI changes and update relevant documentation when workflows change. Never commit `.env`, generated desktop artifacts in `dist/` or `build/`, secrets, or local databases.
