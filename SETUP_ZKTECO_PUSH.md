# ZKTeco Device Configuration - PUSH Mode Setup

## Problem
The ZKTeco device must be able to reach the Laravel server over the same LAN.

## Solution
You need to configure the device's PUSH URL to point to your server.

---

## Step 1: Access ZKTeco Device Web Interface

1. **Open browser:** Go to http://192.168.1.186:8000
2. **Login:** 
   - Username: `admin`
   - Password: (default password - usually `123456` or blank)
3. **Navigate:** Find "Settings" → "Network" or "Attendance Upload"

---

## Step 2: Configure PUSH URL

In the device settings, look for one of these:
- **Attendance Server URL**
- **ADMS Server Address**
- **Push Server URL**
- **Attendance Upload URL**
- **Post URL**

Set it to:
```
http://192.168.50.132:8000/iclock/cdata
```

Alternative formats it might accept:
```
http://192.168.50.132:8000/api/iclock/cdata
192.168.50.132:8000
192.168.50.132 (with port 8000 separately)
```

---

## Step 3: Configure Interval

Set the attendance push interval to:
- **15 seconds** (for real-time updates)
- Or **1 minute** (default)
- Or **5 minutes** (if network is slow)

Make sure the device is configured to upload attendance and operation/user records. When supported by its firmware, the server handshake requests real-time attendance and the device user records; imported PINs and names appear in **Admin → Employee devices**. Unmatched users are held for an administrator to map to an employee and do not create login accounts.

---

## Step 4: Test Connection

1. **In device settings:** Look for "Test Connection" or "Send Test" button
2. **Expected Result:** Connection should succeed (status = OK)

If connection fails:
- Check device can reach 192.168.50.132 with `ping 192.168.50.132`
- Verify server is running: `php artisan serve --host=0.0.0.0 --port=8000`
- Check firewall settings

---

## Step 5: Monitor Attendance

Once configured, fingerprint scans should:
1. Be recorded on the device immediately
2. Be sent to server within 15-60 seconds
3. Appear in the web dashboard at http://192.168.50.132:8000/admin/biometric-devices/1
4. Appear in the HR Admin attendance report, which refreshes every 30 seconds

To fetch older check-in/check-out logs, open the device in **Admin → Biometric devices** and use **Fetch older attendance logs** to select a date range. The server divides longer ranges into consecutive 31-day commands. They are sent as the device polls the server. You can also queue a range from the project directory:

```powershell
php artisan biometric:replay-attendance 1 2026-07-01 2026-07-31
```

Replace `1` with the active push-mode device ID and use the required date range. The request is delivered on that device's next polls and expires after one day without polling. The device must retain the logs and be able to reach the server. Each device command covers at most 31 days; the command batches longer ranges automatically and does not clear device logs.

To fetch the device's registered user IDs and names, open its page in **Admin → Biometric devices** and select **Fetch registered users**. The server queues `DATA QUERY USERINFO` and imports the response into **Device Users**, where unmatched users can be mapped to employees. You can also queue it from the project directory with `php artisan biometric:request-users 1`, replacing `1` with the active push-mode device ID. The terminal must support this ADMS command and be polling this server; only the PIN/ID and name are saved.

For a device on the LAN, Laravel must listen on a LAN-reachable interface, and the configured server address must be the computer's current LAN IP (not `127.0.0.1` or `localhost`). For local development, start the server with:

```powershell
php artisan serve --host=0.0.0.0 --port=8000
```

Only expose the development server on a trusted network and allow the port through the firewall only as required.

---

## Server Status

Your Laravel server is ready to receive data:
- ✅ Running on http://192.168.50.132:8000
- ✅ Endpoint ready: POST /iclock/cdata
- ✅ Database connected
- ✅ Logging enabled

---

## Troubleshooting

### Check if data is being received:

```bash
# View server logs for incoming data
Get-Content storage/logs/laravel.log -Tail 20

# Expected log entry when data arrives:
# "Device pushed attendance: biometric_id=12, time=07:22:14"
```

### Check device connectivity:

```bash
# From your computer, ping the device
ping 192.168.1.186

# Try to access device web interface
http://192.168.1.186:8000
```

### Reset device push settings:

If you can't find the setting, try:
1. Device settings → Reset to defaults
2. Device settings → Network → DHCP (if static IP)
3. Contact ZKTeco support for your model

---

## Quick Command Reference

```bash
# View recent logs (last 50 lines)
Get-Content storage/logs/laravel.log -Tail 50

# Check for ADMS push entries
Get-Content storage/logs/laravel.log -Tail 100 | Select-String "ADMS|attendance|cdata"

# Start server (if not running)
php artisan serve --host=0.0.0.0 --port=8000
```

---

## Device Model Reference

**Your Device:** ZKTeco BRWU232160143
- **Web Interface Port:** 8000 (HTTP ADMS)
- **Push Protocol:** HTTP POST
- **Expected Push Format:** Tab-separated attendance data
- **Push Interval:** Configurable (default: 15-60 seconds)

---

Once you configure the device, fingerprints will be instantly visible in the dashboard! 🎉
