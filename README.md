# Maptech Biometric Employee System

Web-based employee, attendance, and ZKTeco biometric device management system built with Laravel.

## Start here

- [System knowledge-transfer documentation](SYSTEM_KNOWLEDGE_TRANSFER.md) - architecture, roles, attendance data flow, setup, and maintenance.
- [User manual](USER_MANUAL.md) - day-to-day instructions for system users.
- [ZKTeco PUSH setup](SETUP_ZKTECO_PUSH.md) - configure devices to send attendance to the server.

## Quick start

Requirements: PHP 8.2+, Composer, Node.js/npm, and SQLite (or another Laravel-supported database).

From the project directory:

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
php artisan migrate --seed
npm install
npm run build
```

If Composer is not installed globally but `composer.phar` is present in the project, use `php composer.phar` in place of `composer`.

For local development, run these in separate terminals:

```powershell
& "C:\Program Files\php\php.exe" artisan serve --host=0.0.0.0 --port=8000
```

```powershell
npm run dev
```

Open `http://127.0.0.1:8000`. Seeded development accounts use the password `password`; change it before using any non-development environment.

For ZKTeco PUSH, the device must be able to reach the host's LAN address on port 8000. Bind to `0.0.0.0` as above, configure the device to use the host's LAN URL, and allow the port only on a trusted private network. Do not expose the development server to the public internet.

## Employee and attendance features

### Employee management

Super Admins and HR Admins can export active employees to CSV or import new employees from the Employees page. Imports require these columns, in this order:

```text
employee_id, first_name, last_name, email, phone, date_of_birth, gender, address, department, position, joining_date, employment_type, employee_status, employment_status, biometric_id, device_name, monthly_salary, is_active
```

Every imported row must include a biometric ID. Optional profile values may be blank, but all headers must be present. Dates use `YYYY-MM-DD`; department, position, employment type, and employee status names must match existing records. Existing employee IDs are skipped rather than updated. New employee logins use the temporary password `password` and require a password change at first login. Imported employees marked inactive have their Employee-role login disabled.

Use **Deactivate** to retain an employee profile without listing it among active employees. Deactivated profiles appear under **Inactive employees** and can be reactivated. Deactivation disables the linked Employee-role login while retaining attendance and other records. Previously deleted employee profiles are also available there for reactivation.

### Department and position CSV transfer

Super Admins and HR Admins can export and import departments and positions from their respective admin pages. Exported CSVs include active and inactive records. Use the exported headers when preparing imports:

```text
departments: name, code, description, is_active
positions: name, department, description, base_salary, is_active
```

For positions, `department` must match an existing department name. Blank codes, descriptions, and base salaries are allowed; blank `is_active` values default to active. Imports skip existing department names/codes and position names, and report rows that could not be imported.

### HR attendance and DTR

The HR Admin DTR is available at `/admin/attendance/hr-admin` to Super Admins and HR Admins. It supports date, employee, and status filters, and printable DTRs for one or all employees. Deactivated employees and their attendance history are omitted from DTRs and attendance lists.
Saturday and Sunday appear in employee, HR, and printed DTRs as **REST DAY** when no check-in or check-out is recorded. Weekend punches retain their attendance status; these display-only rest-day rows are not saved as attendance records.

HR can submit a request to fill a missing check-in or check-out, but cannot change a punch that already exists. Attendance remains unchanged until a Super Admin approves the request. Super Admins can approve or deny requests under **Admin > Attendance > Punch Requests**; denying requires a reason. HR can see pending or denied requests in the DTR and resubmit a denied request. On approval, the HR reason appears in the DTR Source column and on printed receipts as:

```text
Reason: (submitted reason)
```

When a correction reason is shown, the `Attendance Reconciliation` source label is hidden.

Employees can submit a reflection from My Attendance for a past attendance record marked Absent. HR Admin reviews it first, then a Super Admin gives final approval. The reflection is saved to the attendance record only after final approval; denied requests leave it unchanged, and employees can see the status and decision reason.

## Initial ZKTeco and employee setup

1. Open the ZKTeco device web interface and go to **Cloud Server**, **Network**, or the ADMS/PUSH settings section. The exact menu name depends on the device model.
2. Set the **Server Address** or **ADMS Server Address** to the IP address of the PC/server where this system is deployed, for example `192.168.1.100:8000` or `http://192.168.1.100:8000`. Use the server's LAN IP address, not `127.0.0.1` or `localhost`, because other devices cannot use those addresses to reach the server.
3. Enable ADMS/PUSH mode and set the attendance push interval to 15 seconds or the shortest interval supported by the device. Make sure the server is running with `php artisan serve --host=0.0.0.0 --port=8000` and that port 8000 is allowed through the PC/server firewall.
4. Open `http://127.0.0.1:8000/admin/biometric-devices` on the server. Create or edit the biometric device, enter the exact device serial number, IP address, and port, and set the communication mode to **Push**. Keep the device active.
5. Open `http://127.0.0.1:8000/admin/employees` and manually create or edit each employee. Enter the employee's biometric ID so it exactly matches the PIN/user ID registered on the ZKTeco device. Employees are matched by employee ID, biometric ID, or employee-device mapping.
6. Test the setup by taking a fingerprint or card scan. The punch should be sent to the server in real time and appear in the attendance records.
7. To attach previous attendance logs, export the tab-separated ZKTeco ATTLOG `.dat` file from the device, then open `http://127.0.0.1:8000/admin/attendance/import` as a Super Admin. Select the `.dat` file and, if prompted, choose the matching biometric device. The employee PIN in each row must match an employee ID, biometric ID, or employee-device mapping in the system.

## Tests

```powershell
php artisan test
```

Do not run `migrate:fresh` against a database containing employee or attendance data. See the knowledge-transfer document for database backup and operational guidance.
