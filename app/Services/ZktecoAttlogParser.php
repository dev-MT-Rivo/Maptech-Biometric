<?php

namespace App\Services;

use Carbon\Carbon;

class ZktecoAttlogParser
{
    private const PUNCH_STATUS_CODES = ['0', '1', '2', '3', '4', '5'];

    public function parseLine(string $line): ?array
    {
        $rawLine = trim($line);
        if ($rawLine === '' || stripos($rawLine, 'ATTLOG') !== false || str_starts_with($rawLine, 'SN=')) {
            return null;
        }

        $parts = preg_split('/\t+/', $rawLine);
        if (count($parts) < 2) {
            return null;
        }

        $pin = trim($parts[0]);
        $time = trim($parts[1]);
        if ($pin === '' || $time === '') {
            return null;
        }

        $third = trim($parts[2] ?? '0');
        $fourth = trim($parts[3] ?? '');
        if (
            count($parts) >= 4
            && ! in_array($third, self::PUNCH_STATUS_CODES, true)
            && in_array($fourth, self::PUNCH_STATUS_CODES, true)
        ) {
            $status = $fourth;
            $verificationCode = $third;
        } else {
            $status = $third;
            $verificationCode = $fourth !== '' ? $fourth : null;
        }

        if (! is_numeric($status)) {
            return null;
        }

        try {
            $timestamp = Carbon::parse($time)->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }

        return [
            'pin' => $pin,
            'timestamp' => $timestamp,
            'status' => $status,
            'verification_code' => $verificationCode,
            'work_code' => isset($parts[4]) ? trim($parts[4]) : null,
            'reserved' => isset($parts[5]) ? trim($parts[5]) : null,
            'raw_line' => $rawLine,
        ];
    }
}
