<?php

namespace App\Http\Controllers\Api;
use Illuminate\Http\Exceptions\HttpResponseException;
use App\Repositories\Contracts\KsAgentRepositoryInterface;
use App\Http\Controllers\Controller;
use App\Models\OtpCode;
use App\Models\PasswordResetLog;
use App\Models\User;
use RuntimeException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;

class AuthController extends Controller
{
    private const MAX_RESET_PER_MONTH = 3;
    private const OTP_TTL_MINUTES = 2;
    private const MAX_ATTEMPTS = 3;
    private const TOKEN_TTL_MINUTES = 720;
    private const PHONE_RULE = 'regex:/^08\d{8,11}$/';
    private const PASSWORD_RULE = 'regex:/^(?=.*[A-Za-z])(?=.*\d).{8,}$/';
    public const KUNCI_AGEN = 'agen-verif:';
    public const SESI_AGEN_MENIT = 10;

    public function otpRequest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', self::PHONE_RULE],
            'mode' => ['required', Rule::in(['register', 'reset', 'agen'])],
            'channel' => ['nullable', Rule::in(['whatsapp', 'sms'])],
        ]);

        $exists = User::where('phone', $data['phone'])->exists();

        if ($data['mode'] === 'register' && $exists) {
            Log::info('AUTH otp_request ditolak: nomor sudah terdaftar', [
                'phone' => $this->maskPhone($data['phone']),
                'mode' => 'register',
                'ip' => $request->ip(),
            ]);
            return response()->json(['message' => 'Nomor HP sudah terdaftar'], 422);
        }

        if ($data['mode'] === 'reset' && !$exists) {
            Log::info('AUTH otp_request reset untuk nomor tidak terdaftar', [
                'phone' => $this->maskPhone($data['phone']),
                'ip' => $request->ip(),
            ]);
            return response()->json(['message' => 'Jika nomor terdaftar, kode OTP dikirim']);
        }

        if ($data['mode'] === 'agen') {
    $sesi = Cache::get(self::KUNCI_AGEN . $data['phone']);
    if (!$sesi || User::where('phone', $data['phone'])->exists()) {
        return response()->json(['message' => 'Verifikasi NIK belum berhasil atau sesi sudah habis'], 422);
    }
}

        $code = (string) random_int(100000, 999999);
        OtpCode::where('phone', $data['phone'])
            ->where('mode', $data['mode'])
            ->whereNull('used_at')
            ->delete();

        OtpCode::create([
            'phone' => $data['phone'],
            'mode' => $data['mode'],
            'code_hash' => hash('sha256', $code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(self::OTP_TTL_MINUTES),
        ]);
        Log::info('AUTH OTP', [
            'phone' => $data['phone'],
            'mode' => $data['mode'],
            'channel' => $data['channel'] ?? 'sms',
            'kode' => $code,
        ]);
        Log::info('AUTH otp_request dibuat', [
            'phone' => $this->maskPhone($data['phone']),
            'mode' => $data['mode'],
            'ip' => $request->ip(),
        ]);

        return response()->json(['message' => 'Kode OTP dikirim']);
    }

    public function otpVerify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', self::PHONE_RULE],
            'otp' => ['required', 'digits:6'],
            'mode' => ['required', Rule::in(['register', 'reset'])],
        ]);

        if (!$this->findValidOtp($data['phone'], $data['otp'], $data['mode'])) {
            return response()->json(['message' => 'Kode OTP salah atau sudah kedaluwarsa'], 422);
        }

        return response()->json(['message' => 'OTP valid']);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('phone', $data['phone'])->first();

        if (!$user || !Hash::check($data['password'], $user->password)) {
            Log::warning('AUTH login gagal', [
                'phone' => $this->maskPhone($data['phone']),
                'ip' => $request->ip(),
                'alasan' => $user ? 'password salah' : 'nomor tidak terdaftar',
            ]);
            return response()->json(['message' => 'Nomor HP atau password salah'], 422);
        }

        Log::info('AUTH login berhasil', [
            'user_id' => $user->id,
            'phone' => $this->maskPhone($data['phone']),
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'message' => 'Login berhasil',
            'token' => $this->issueToken($user),
            'expires_in' => self::TOKEN_TTL_MINUTES * 60,
            'user' => $user->only('id', 'phone'),
        ]);
    }
    
public function register(Request $request, KsAgentRepositoryInterface $ksAgent): JsonResponse
{
    $data = $request->validate([
        'phone' => ['required', self::PHONE_RULE],
        'password' => ['required', self::PASSWORD_RULE],
        'otp' => ['required', 'digits:6'],
    ]);

    if (User::where('phone', $data['phone'])->exists()) {
        return response()->json(['message' => 'Nomor HP sudah terdaftar, silakan login'], 422);
    }

    try {
        $agenLama = $ksAgent->adaNoTelp($data['phone']);
    } catch (RuntimeException $e) {
        return response()->json(['message' => 'Layanan sedang tidak tersedia, coba lagi nanti'], 503);
    }

    if ($agenLama) {
        return response()->json([
            'message' => 'Nomor ini terdaftar sebagai agen, silakan verifikasi akun agen',
        ], 422);
    }
    $otp = $this->findValidOtp($data['phone'], $data['otp'], 'register');
    $user = DB::transaction(function () use ($data, $otp) {
        $otp->update(['used_at' => now()]);

        return User::create([
            'name' => $data['phone'],
            'status' => 'none',
            'phone' => $data['phone'],
            'akses' => null,
            'password' => $data['password'],
        ]);
    });

    Log::info('AUTH register berhasil', [
        'user_id' => $user->id,
        'phone' => $this->maskPhone($data['phone']),
        'ip' => $request->ip(),
    ]);

    return response()->json([
        'message' => 'Akun berhasil dibuat',
        'token' => $this->issueToken($user),
        'expires_in' => self::TOKEN_TTL_MINUTES * 60,
        'user' => $user->only('id', 'phone'),
    ], 201);
}

public function passwordReset(Request $request): JsonResponse
{
    $data = $request->validate([
        'phone' => ['required', self::PHONE_RULE],
        'otp' => ['required', 'digits:6'],
        'password' => ['required', self::PASSWORD_RULE],
    ]);

    $user = User::where('phone', $data['phone'])->first();
    $otp = $user ? $this->findValidOtp($data['phone'], $data['otp'], 'reset') : null;

    if (!$user || !$otp) {
        return response()->json(['message' => 'Kode OTP salah atau sudah kedaluwarsa'], 422);
    }

    $used = PasswordResetLog::where('user_id', $user->id)
        ->where('created_at', '>=', now()->startOfMonth())
        ->count();

    if ($used >= self::MAX_RESET_PER_MONTH) {
        Log::warning('AUTH password reset ditolak: batas bulanan', [
            'user_id' => $user->id,
            'phone' => $this->maskPhone($data['phone']),
            'ip' => $request->ip(),
        ]);
        return response()->json([
            'message' => 'Reset password bulan ini sudah mencapai batas 3 kali',
        ], 429);
    }

    DB::transaction(function () use ($user, $otp, $data) {
        $otp->update(['used_at' => now()]);
        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        $user->tokens()->delete();
        PasswordResetLog::create(['user_id' => $user->id]);
    });

    $remaining = self::MAX_RESET_PER_MONTH - ($used + 1);

    Log::info('AUTH password reset berhasil', [
        'user_id' => $user->id,
        'phone' => $this->maskPhone($data['phone']),
        'sisa_bulan_ini' => $remaining,
        'ip' => $request->ip(),
    ]);

    return response()->json([
        'message' => 'Password berhasil diganti',
        'remaining' => $remaining,
    ]);
}

public function passwordChange(Request $request): JsonResponse
{
    $data = $request->validate([
        'current_password' => ['required', 'string'],
        'password' => ['required', self::PASSWORD_RULE, 'different:current_password'],
    ]);

    $user = $request->user();
    if (!Hash::check($data['current_password'], $user->password)) {
        return response()->json(['message' => 'Password lama salah'], 422);
    }

    $user->forceFill(['password' => Hash::make($data['password'])])->save();
    // Cabut token di perangkat lain, token yang dipakai sekarang tetap hidup
    $current = $user->currentAccessToken();
    $user->tokens()->where('id', '!=', $current->id)->delete();
    return response()->json(['message' => 'Password berhasil diganti']);
}

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->currentAccessToken()->delete();

        Log::info('AUTH logout', ['user_id' => $user->id, 'ip' => $request->ip()]);

        return response()->json(['message' => 'Logout berhasil']);
    }

    private function findValidOtp(string $phone, string $otp, string $mode): OtpCode
{
    $record = OtpCode::where('phone', $phone)
        ->where('mode', $mode)
        ->whereNull('used_at')
        ->latest()
        ->first();

    if (!$record || $record->expires_at->isPast()) {
        $this->gagalOtp('Kode OTP sudah kedaluwarsa, minta kode baru');
    }

    if ($record->attempts >= self::MAX_ATTEMPTS) {
        $this->gagalOtp('Percobaan habis, minta kode OTP baru');
    }

    if (!hash_equals($record->code_hash, hash('sha256', $otp))) {
        $record->increment('attempts');
        $sisa = self::MAX_ATTEMPTS - $record->attempts;

        Log::warning('AUTH otp salah', [
            'phone' => $this->maskPhone($phone),
            'mode' => $mode,
            'percobaan' => $record->attempts,
        ]);

        $this->gagalOtp($sisa > 0
            ? "Kode OTP salah. Sisa percobaan: {$sisa}"
            : 'Percobaan habis, minta kode OTP baru');
    }

    return $record;
}

private function gagalOtp(string $pesan): never
{
    throw new HttpResponseException(response()->json(['message' => $pesan], 422));
}

    private function issueToken(User $user): string
    {
        return $user->createToken('mobile', ['*'], now()->addMinutes(self::TOKEN_TTL_MINUTES))
            ->plainTextToken;
    }
    private function maskPhone(string $phone): string
    {
        $len = strlen($phone);
        return substr($phone, 0, 4) . str_repeat('*', max($len - 7, 0)) . substr($phone, -3);
    }

// POST agent/verifikasi/otp
public function agenVerifikasiOtp(Request $request): JsonResponse
{
    $data = $request->validate([
        'no_telp' => ['required', self::PHONE_RULE],
        'otp' => ['required', 'digits:6'],
    ]);

    $kunci = self::KUNCI_AGEN . $data['no_telp'];
    $sesi = Cache::get($kunci);

    if (!$sesi || User::where('phone', $data['no_telp'])->exists()) {
        return response()->json(['message' => 'Sesi verifikasi sudah habis, ulangi dari awal'], 422);
    }

    // Melempar 422 kalau OTP salah, kedaluwarsa, atau percobaan habis
    $otp = $this->findValidOtp($data['no_telp'], $data['otp'], 'agen');

    $user = DB::transaction(function () use ($data, $otp, $sesi) {
        $otp->update(['used_at' => now()]);

        return User::create([
            'phone' => $data['no_telp'],
            'password' => Crypt::decryptString($sesi['password']),
            'name' => $sesi['nama'] ?? null,
            'status' => 'active',
            'akses' => 'dtagen',
        ]);
    });

    Cache::forget($kunci);

    Log::info('AUTH agen verifikasi berhasil', [
        'user_id' => $user->id,
        'phone' => $this->maskPhone($data['no_telp']),
        'ip' => $request->ip(),
    ]);

    return response()->json([
        'message' => 'Verifikasi berhasil',
        'token' => $this->issueToken($user),
        'expires_in' => self::TOKEN_TTL_MINUTES * 60,
    ]);
}
}