<?php

namespace App\Repositories;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class WilayahRepository
{
    private const FIELDS = ['Provinsi', 'Kota', 'Kecamatan', 'Kelurahan'];

    public function provinsi(): array
    {
        return $this->daftar('wilayah.provinsi', [], 'Provinsi');
    }

    public function kota(string $provinsi): array
    {
        return $this->daftar(
            'wilayah.kota.' . $provinsi,
            ['Provinsi' => $provinsi],
            'Kota'
        );
    }

    public function kecamatan(string $kota, string $provinsi): array
    {
        return $this->daftar(
            'wilayah.kecamatan.' . $provinsi . '.' . $kota,
            ['Provinsi' => $provinsi, 'Kota' => $kota],
            'Kecamatan'
        );
    }

    public function kelurahan(string $kecamatan, string $kota, string $provinsi): array
    {
        return $this->daftar(
            'wilayah.kelurahan.' . $provinsi . '.' . $kota . '.' . $kecamatan,
            ['Provinsi' => $provinsi, 'Kota' => $kota, 'Kecamatan' => $kecamatan],
            'Kelurahan'
        );
    }

    private function daftar(string $cacheKey, array $terisi, string $level): array
    {
        $cached = Cache::get($cacheKey);
        if (!empty($cached)) {
            return $cached;
        }

        $filter = array_merge(array_fill_keys(self::FIELDS, ''), $terisi);

        $res = Http::timeout(15)->acceptJson()->post(config('services.ksapi.url'), [
            'api_appklikwilayah' => [$filter],
        ]);

        if ($res->failed()) {
            throw new RuntimeException('Layanan ksapisvr tidak merespons');
        }

        $body = $res->json();
        $items = is_array($body) ? ($body[$level] ?? []) : [];

        $hasil = collect($items)
            ->filter(fn ($i) => is_array($i)
                && trim((string) ($i['Kode'] ?? '')) !== ''
                && trim((string) ($i['Keterangan'] ?? '')) !== '')
            ->map(fn ($i) => [
                'value' => trim($i['Kode']),
                'label' => trim($i['Keterangan']),
                'angka' => ctype_digit(trim($i['Kode'])),
            ])
            ->sortBy('angka')
            ->unique('label')
            ->sortBy('label')
            ->map(fn ($i) => ['value' => $i['value'], 'label' => $i['label']])
            ->values()
            ->all();

        if (!empty($hasil)) {
            Cache::put($cacheKey, $hasil, now()->addDay());
        }

        return $hasil;
    }
}