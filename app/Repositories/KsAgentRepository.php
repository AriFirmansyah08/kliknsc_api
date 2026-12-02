<?php

namespace App\Repositories;

use App\Repositories\Contracts\KsAgentRepositoryInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class KsAgentRepository implements KsAgentRepositoryInterface
{
    private const CACHE_TTL_MINUTES = 5;

    public function adaNoTelp(string $noTelp): bool
    {
        return $this->cari($noTelp) !== null;
    }

    public function cari(string $noTelp): ?array
    {
        $noTelp = $this->normalize($noTelp);
        $key = 'ksapi:agen:' . $noTelp;
        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached;
        }

        $agen = $this->fetchAgen($noTelp);
        if ($agen !== null) {
            Cache::put($key, $agen, now()->addMinutes(self::CACHE_TTL_MINUTES));
        }
        return $agen;
    }

    public function cariNip(string $nip): ?array
    {
        $body = $this->kirim([
            'api_appkliknipref' => [['Request' => $nip]],
        ]);

        if (!$this->sukses($body)) {
            return null;
        }

        $d = $body['DetailDataReferensi'][0] ?? null;
        if (!is_array($d)) {
            return null;
        }

        return [
            'nip' => $d['NIP'] ?? null,
            'nama' => $d['NAMA'] ?? null,
            'jabatan' => $d['JABATAN'] ?? null,
            'divisi' => $d['DIVISI'] ?? null,
            'cabang' => $d['CABANG'] ?? null,
        ];
    }

    private function fetchAgen(string $noTelp): ?array
    {
        $body = $this->kirim([
            'api_kliknscdtagent' => [['Request' => $noTelp, 'NoKtp' => '']],
        ]);
        if (!$this->sukses($body)) {
            return null;
        }

        foreach ($body['DetailDataAgent'] ?? [] as $agen) {
            if (!is_array($agen)) {
                continue;
            }
            if ($this->normalize((string) ($agen['NoTelp'] ?? '')) === $noTelp) {
                return [
                    'NoTelp' => $agen['NoTelp'],
                    'NoKtp' => $agen['NoKtp'],
                    'NamaAgen' => $agen['NamaAgen'] ?? null,
                    'Cabang' => $agen['Cabang'] ?? null,
                    'JnsAgen' => $agen['JnsAgen'] ?? null,
                    'StatusAgen' => $agen['StatusAgen'] ?? null,
                ];
            }
        }
        return null;
    }

    private function kirim(array $payload): array
    {
        $res = Http::timeout(15)
            ->acceptJson()
            ->post(config('services.ksapi.url'), $payload);

        if ($res->failed()) {
            throw new RuntimeException('ksapisvr HTTP ' . $res->status());
        }
        $body = $res->json();
        if (!is_array($body) || !array_key_exists('Status', $body)) {
            throw new RuntimeException('Respons ksapisvr tidak valid');
        }
        return $body;
    }

    // Status dari ksapisvr berupa string "true"/"false"
    private function sukses(array $body): bool
    {
        return filter_var($body['Status'], FILTER_VALIDATE_BOOLEAN);
    }

    public function adaNik(string $nik): bool
{
    $body = $this->kirim([
        'api_kliknscdtagent' => [['Request' => '', 'NoKtp' => $nik]],
    ]);

    if (!$this->sukses($body)) {
        return false;
    }

    foreach ($body['DetailDataAgent'] ?? [] as $agen) {
        if (is_array($agen) && (string) ($agen['NoKtp'] ?? '') === $nik) {
            return true;
        }
    }
    return false;
}

    private function normalize(string $v): string
    {
        return preg_replace('/\D/', '', $v);
    }

    public function cekSpk(string $noHp): bool
{
    $body = $this->kirim([
        'api_appkliknsc' => [['Request' => 'KLIKNSC']],
        'Data' => [['NoHp' => $noHp]],
    ]);

    return $this->sukses($body);
}
}