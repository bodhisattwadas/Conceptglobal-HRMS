# Timesheet Desktop

Standalone Python desktop application for project/task-based timesheets.

This build uses only the Python standard library:

- Tkinter for the desktop UI
- SQLite for local storage
- `unittest` for tests

## Run

```bash
cd timesheet_desktop
python -m timesheet_desktop
```

The app starts with a Laravel login screen and syncs timesheets through:

```text
https://hrms.consolinfotech.com/api/desktop
```

Run the Laravel app and make sure migrations are applied before logging in:

```bash
php artisan migrate
php artisan db:seed
php artisan serve
```

Test login credentials:

```text
Laravel URL: https://hrms.consolinfotech.com/
Email: admin@horilla.test
Password: password
```

Timesheet workflow:

- `Save Draft` saves the entry to Laravel as `draft`.
- Clicking a draft row in `All Timesheets` reopens it in `Create New` so work can resume.
- `Save and Submit Final` saves the entry to Laravel as `submitted`.

## Run Tests

```bash
cd timesheet_desktop
python -B -m unittest discover -s tests
```

## Build Windows Installer

Prerequisites:

- Python 3.11 or later
- PyInstaller: `python -m pip install pyinstaller`
- Inno Setup 6 installed on Windows

Build the app folder and installer:

```powershell
cd timesheet_desktop
powershell -ExecutionPolicy Bypass -File packaging\build-windows.ps1
```

If Inno Setup is not installed yet, you can still build the app folder only:

```powershell
cd timesheet_desktop
python -m PyInstaller packaging\pyinstaller.spec --clean --noconfirm
```

The PyInstaller single-file app is written to `dist\TimesheetDesktop.exe`.
The installer output is written to `dist\installer\TimesheetDesktop-Setup.exe`.


