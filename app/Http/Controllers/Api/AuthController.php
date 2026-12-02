<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;

class AuthController extends Controller
{
    /**
     * Generate a strong random temporary password compatible with frontend EM().
     */
    private function generateTempPassword(int $length = 8): string
    {
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $symbols = '!@#$%&*';

        $chars = [
            $letters[random_int(0, strlen($letters) - 1)],
            $letters[random_int(0, strlen($letters) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $symbols[random_int(0, strlen($symbols) - 1)],
        ];

        $all = $letters . $digits . $symbols;
        while (count($chars) < $length) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }

        shuffle($chars);
        return implode('', $chars);
    }

    /**
     * Check whether real SMTP email delivery is configured on the Laravel server.
     */
    private function isSmtpConfigured(): bool
    {
        $mailer = config('mail.default');
        $host = config('mail.mailers.smtp.host');
        $username = config('mail.mailers.smtp.username');

        return $mailer === 'smtp'
            && !empty($host)
            && $host !== '127.0.0.1'
            && !empty($username)
            && $username !== 'null';
    }

    /**
     * Send transactional account email via Laravel Mail (when SMTP is configured).
     */
    private function sendEmailViaLaravel(string $to, string $subject, string $body): bool
    {
        if (!$this->isSmtpConfigured()) {
            return false;
        }

        try {
            Mail::raw($body, function ($message) use ($to, $subject) {
                $message->to($to)->subject($subject);
            });
            return true;
        } catch (\Throwable $th) {
            \Log::warning('[IARMS Auth] Gagal kirim email via Laravel SMTP: ' . $th->getMessage());
            return false;
        }
    }

    /**
     * Filter out demo accounts from registeredUsers list.
     */
    private function getRegisteredUsers(): array
    {
        $users = AppState::getVal('registeredUsers', []);
        if (!is_array($users)) {
            return [];
        }

        return array_values(array_filter($users, function ($u) {
            if (!is_array($u) || empty($u['uid'])) {
                return false;
            }
            $uid = (string) $u['uid'];
            $nik = strtoupper((string) ($u['nik'] ?? ''));
            return !str_starts_with($uid, 'demo-')
                && empty($u['isDemo'])
                && !str_starts_with($nik, 'DEMO-');
        }));
    }

    /**
     * Persist registeredUsers to SQLite app_states and return sanitized list.
     */
    private function saveRegisteredUsers(array $users): void
    {
        AppState::setVal('registeredUsers', array_values($users));
        AppState::setVal('lastUpdated', now()->toISOString());
    }

    public function register(Request $request)
    {
        try {
            $nik = trim((string) $request->input('nik', ''));
            $email = strtolower(trim((string) $request->input('email', '')));
            $displayName = trim((string) $request->input('displayName', $request->input('name', '')));
            $department = trim((string) $request->input('department', ''));
            $jobTitle = trim((string) $request->input('jobTitle', ''));
            $role = trim((string) $request->input('role', 'auditee'));
            $isInternalAudit = (bool) $request->input('isInternalAudit', false);
            $allowedMenus = $request->input('allowedMenus', []);
            $tempPassword = trim((string) ($request->input('tempPassword') ?: $this->generateTempPassword(8)));

            if ($nik === '') {
                return response()->json(['success' => false, 'message' => 'NIK (Nomor Induk Karyawan) wajib diisi.'], 422);
            }
            if ($email === '' || !str_contains($email, '@')) {
                return response()->json(['success' => false, 'message' => 'Alamat email tidak valid.'], 422);
            }

            $users = $this->getRegisteredUsers();
            foreach ($users as $existing) {
                $existingNik = strtolower(trim((string) ($existing['nik'] ?? '')));
                $existingEmail = strtolower(trim((string) ($existing['email'] ?? '')));
                if ($existingNik === strtolower($nik)) {
                    $name = $existing['displayName'] ?? $nik;
                    $exEmail = $existing['email'] ?? $email;
                    return response()->json([
                        'success' => false,
                        'isDuplicate' => true,
                        'message' => "NIK \"{$nik}\" sudah terdaftar atas nama {$name} ({$exEmail}). Silakan masuk atau gunakan \"Kirim Ulang Password\" jika belum menerima email."
                    ], 409);
                }
                if ($existingEmail === $email) {
                    $exNik = $existing['nik'] ?? '';
                    return response()->json([
                        'success' => false,
                        'isDuplicate' => true,
                        'message' => "Email \"{$email}\" sudah terdaftar dengan NIK {$exNik}. Silakan gunakan menu Masuk."
                    ], 409);
                }
            }

            $uid = 'usr_' . base_convert((string) round(microtime(true) * 1000), 10, 36) . substr(md5((string) random_int(1, 999999)), 0, 4);
            $now = now()->toISOString();

            $userRecord = [
                'uid' => $uid,
                'nik' => $nik,
                'displayName' => $displayName ?: "Karyawan ({$nik})",
                'email' => $email,
                'role' => $isInternalAudit ? 'auditor' : ($role ?: 'auditee'),
                'isInternalAudit' => $isInternalAudit,
                'department' => $department ?: ($isInternalAudit ? 'Internal Audit' : 'Operasional & Unit Kerja'),
                'jobTitle' => $jobTitle ?: ($isInternalAudit ? 'Internal Auditor' : 'Auditee / PIC'),
                'createdAt' => $now,
                'lastLoginAt' => $now,
                'isCustomAccount' => true,
                'mustChangePassword' => true,
                'tempPassword' => $tempPassword,
                'password' => $tempPassword,
                'welcomeEmailSent' => true,
                'allowedMenus' => is_array($allowedMenus) ? $allowedMenus : [],
            ];

            $users[] = $userRecord;
            $this->saveRegisteredUsers($users);

            $body = "Halo {$userRecord['displayName']},\n\n"
                . "Pendaftaran akun IARMS Anda telah berhasil.\n\n"
                . "Berikut adalah detail akses Anda:\n"
                . "NIK: {$nik}\n"
                . "Email: {$email}\n"
                . "Password Sementara: {$tempPassword}\n\n"
                . "Silakan gunakan informasi ini untuk login ke dalam aplikasi. Saat login pertama kali, Anda diwajibkan mengganti password.\n\n"
                . "Salam,\nTim IARMS";

            $emailSent = $this->sendEmailViaLaravel($email, 'Informasi Akun & Pendaftaran IARMS Berhasil', $body);

            $safeUser = $userRecord;
            unset($safeUser['password'], $safeUser['tempPassword']);

            return response()->json([
                'success' => true,
                'user' => $safeUser,
                'generatedPassword' => $tempPassword,
                'smtpConfigured' => $this->isSmtpConfigured(),
                'emailSent' => $emailSent,
                'emailMethod' => $emailSent ? 'laravel_smtp' : 'pending_fallback',
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memproses pendaftaran di server: ' . $th->getMessage(),
            ], 500);
        }
    }

    public function resendPassword(Request $request)
    {
        try {
            $nik = trim((string) $request->input('nik', ''));
            $emailInput = strtolower(trim((string) $request->input('email', '')));
            $newPassword = trim((string) ($request->input('newPassword') ?: $this->generateTempPassword(8)));

            if ($nik === '') {
                return response()->json(['success' => false, 'message' => 'Nomor Induk Karyawan (NIK) wajib diisi.'], 422);
            }

            $users = $this->getRegisteredUsers();
            $foundIdx = null;
            foreach ($users as $idx => $u) {
                if (strtolower(trim((string) ($u['nik'] ?? ''))) === strtolower($nik)) {
                    $foundIdx = $idx;
                    break;
                }
            }

            $existing = $foundIdx !== null ? $users[$foundIdx] : null;
            $email = $emailInput ?: strtolower(trim((string) ($existing['email'] ?? '')));

            if ($email === '' || !str_contains($email, '@')) {
                return response()->json(['success' => false, 'message' => 'Alamat email belum terisi atau tidak valid.'], 422);
            }

            $now = now()->toISOString();
            if ($foundIdx !== null) {
                $users[$foundIdx]['email'] = $email;
                $users[$foundIdx]['tempPassword'] = $newPassword;
                $users[$foundIdx]['password'] = $newPassword;
                $users[$foundIdx]['mustChangePassword'] = true;
                $users[$foundIdx]['welcomeEmailSent'] = true;
                $users[$foundIdx]['lastLoginAt'] = $now;
                $targetUser = $users[$foundIdx];
            } else {
                $isIa = (bool) $request->input('isInternalAudit', false);
                $targetUser = [
                    'uid' => 'usr_' . base_convert((string) round(microtime(true) * 1000), 10, 36) . substr(md5((string) random_int(1, 999999)), 0, 4),
                    'nik' => $nik,
                    'displayName' => trim((string) $request->input('displayName', $request->input('name', ''))) ?: "Karyawan ({$nik})",
                    'email' => $email,
                    'role' => $isIa ? 'auditor' : trim((string) $request->input('role', 'auditee')),
                    'isInternalAudit' => $isIa,
                    'department' => trim((string) $request->input('department', '')) ?: ($isIa ? 'Internal Audit' : 'Operasional & Unit Kerja'),
                    'jobTitle' => trim((string) $request->input('jobTitle', '')) ?: ($isIa ? 'Internal Auditor' : 'Auditee / PIC'),
                    'createdAt' => $now,
                    'lastLoginAt' => $now,
                    'isCustomAccount' => true,
                    'mustChangePassword' => true,
                    'tempPassword' => $newPassword,
                    'password' => $newPassword,
                    'welcomeEmailSent' => true,
                    'allowedMenus' => is_array($request->input('allowedMenus')) ? $request->input('allowedMenus') : [],
                ];
                $users[] = $targetUser;
            }

            $this->saveRegisteredUsers($users);

            $body = "Halo {$targetUser['displayName']},\n\n"
                . "Berikut adalah kata sandi sementara baru untuk akun IARMS Anda:\n"
                . "NIK: {$nik}\n"
                . "Email: {$email}\n"
                . "Password Sementara: {$newPassword}\n\n"
                . "Silakan login dan segera buat kata sandi baru Anda.\n\n"
                . "Salam,\nTim IARMS";

            $emailSent = $this->sendEmailViaLaravel($email, 'Kirim Ulang Password Sementara Akun IARMS', $body);

            $safeUser = $targetUser;
            unset($safeUser['password'], $safeUser['tempPassword']);

            return response()->json([
                'success' => true,
                'email' => $email,
                'user' => $safeUser,
                'generatedPassword' => $newPassword,
                'smtpConfigured' => $this->isSmtpConfigured(),
                'emailSent' => $emailSent,
                'message' => $emailSent
                    ? "Password acak baru telah dikirimkan ke email {$email}. Silakan cek kotak masuk atau folder spam Anda."
                    : "Password acak baru telah dibuat di server untuk akun {$nik}.",
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal memproses kirim ulang password: ' . $th->getMessage(),
            ], 500);
        }
    }

    public function resetPasswordRequest(Request $request)
    {
        try {
            $identifier = strtolower(trim((string) $request->input('identifier', $request->input('nik', ''))));
            if ($identifier === '') {
                return response()->json(['success' => false, 'message' => 'Masukkan NIK atau Email terdaftar Anda.'], 422);
            }

            $users = $this->getRegisteredUsers();
            $target = null;
            foreach ($users as $u) {
                $uNik = strtolower(trim((string) ($u['nik'] ?? '')));
                $uEmail = strtolower(trim((string) ($u['email'] ?? '')));
                if ($uNik === $identifier || $uEmail === $identifier) {
                    $target = $u;
                    break;
                }
            }

            if (!$target || empty($target['email'])) {
                return response()->json([
                    'success' => false,
                    'message' => "Akun dengan NIK/Email \"{$identifier}\" belum terdaftar di server.",
                ], 404);
            }

            $otp = (string) ($request->input('otp') ?: random_int(100000, 999999));
            $nikKey = strtolower(trim((string) $target['nik']));

            Cache::put("iarms_otp_{$nikKey}", [
                'nik' => $target['nik'],
                'email' => $target['email'],
                'otp' => $otp,
            ], now()->addMinutes(15));

            $body = "Halo {$target['displayName']},\n\n"
                . "Kode OTP verifikasi reset kata sandi IARMS Anda adalah:\n"
                . "OTP: {$otp}\n\n"
                . "Kode ini berlaku selama 15 menit.\n\n"
                . "Salam,\nTim IARMS";

            $emailSent = $this->sendEmailViaLaravel($target['email'], 'Kode OTP Reset Kata Sandi IARMS', $body);

            return response()->json([
                'success' => true,
                'nik' => $target['nik'],
                'email' => $target['email'],
                'name' => $target['displayName'] ?? '',
                'otp' => $otp,
                'smtpConfigured' => $this->isSmtpConfigured(),
                'emailSent' => $emailSent,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'message' => $th->getMessage()], 500);
        }
    }

    public function resetPasswordVerify(Request $request)
    {
        try {
            $nik = trim((string) $request->input('nik', ''));
            $otp = trim((string) $request->input('otp', ''));
            $newPassword = (string) $request->input('newPassword', '');

            if (strlen($otp) !== 6) {
                return response()->json(['success' => false, 'message' => 'Masukkan 6 digit kode OTP dengan lengkap.'], 422);
            }
            if (strlen($newPassword) < 6) {
                return response()->json(['success' => false, 'message' => 'Kata sandi baru minimal harus 6 karakter.'], 422);
            }

            $cached = Cache::get('iarms_otp_' . strtolower($nik));
            if (!$cached || ($cached['otp'] ?? '') !== $otp) {
                return response()->json(['success' => false, 'message' => 'Kode OTP salah atau sudah kedaluwarsa.'], 422);
            }

            $users = $this->getRegisteredUsers();
            $updatedUser = null;
            foreach ($users as $idx => $u) {
                if (strtolower(trim((string) ($u['nik'] ?? ''))) === strtolower($nik)) {
                    $users[$idx]['password'] = $newPassword;
                    unset($users[$idx]['tempPassword']);
                    $users[$idx]['mustChangePassword'] = false;
                    $users[$idx]['lastLoginAt'] = now()->toISOString();
                    $updatedUser = $users[$idx];
                    break;
                }
            }

            if (!$updatedUser) {
                return response()->json(['success' => false, 'message' => 'Pengguna tidak ditemukan.'], 404);
            }

            $this->saveRegisteredUsers($users);
            Cache::forget('iarms_otp_' . strtolower($nik));

            unset($updatedUser['password'], $updatedUser['tempPassword']);

            return response()->json([
                'success' => true,
                'user' => $updatedUser,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'message' => $th->getMessage()], 500);
        }
    }

    public function changePassword(Request $request)
    {
        try {
            $nik = trim((string) $request->input('nik', ''));
            $oldPassword = (string) $request->input('oldPassword', '');
            $newPassword = (string) $request->input('newPassword', '');

            if ($nik === '' || strlen($newPassword) < 6) {
                return response()->json(['success' => false, 'message' => 'NIK dan kata sandi baru (min. 6 karakter) wajib diisi.'], 422);
            }

            $users = $this->getRegisteredUsers();
            $foundIdx = null;
            foreach ($users as $idx => $u) {
                if (strtolower(trim((string) ($u['nik'] ?? ''))) === strtolower($nik)) {
                    $foundIdx = $idx;
                    break;
                }
            }

            if ($foundIdx === null) {
                return response()->json(['success' => false, 'message' => "Pengguna NIK {$nik} tidak ditemukan."], 404);
            }

            $target = $users[$foundIdx];
            $storedPass = $target['password'] ?? $target['tempPassword'] ?? null;
            if (!$request->boolean('forceFirstLogin') && $storedPass !== null && $storedPass !== $oldPassword) {
                return response()->json(['success' => false, 'message' => 'Kata sandi lama / sementara salah.'], 422);
            }

            $users[$foundIdx]['password'] = $newPassword;
            unset($users[$foundIdx]['tempPassword']);
            $users[$foundIdx]['mustChangePassword'] = false;
            $users[$foundIdx]['welcomeEmailSent'] = true;
            $users[$foundIdx]['lastLoginAt'] = now()->toISOString();

            $this->saveRegisteredUsers($users);

            $safeUser = $users[$foundIdx];
            unset($safeUser['password'], $safeUser['tempPassword']);

            return response()->json([
                'success' => true,
                'user' => $safeUser,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['success' => false, 'message' => $th->getMessage()], 500);
        }
    }
}
