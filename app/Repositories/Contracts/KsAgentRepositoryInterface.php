<?php

namespace App\Repositories\Contracts;

interface KsAgentRepositoryInterface
{
    public function adaNoTelp(string $noTelp): bool;

    public function cari(string $noTelp): ?array;

    public function cariNip(string $nip): ?array;

    public function adaNik(string $nik): bool;

    public function cekSpk(string $noHp): bool;
}