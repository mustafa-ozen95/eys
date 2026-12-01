<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\OsUpdate\OsUpdateShell;
use App\Services\Rotation\RotationException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Güncelleme bağlantısının soketi TCP_USER_TIMEOUT taşır: kurulum sürerken
 * sessizce kaybolan makine ~15 dk (tcp_retries2) değil, yoklama + bu süre
 * içinde anlaşılır (gerçek sshd ile ölçüldü: 75 sn).
 */
class OsUpdateShellSocketTest extends TestCase
{
    #[Test]
    public function soket_yanitsiz_veriyi_verilen_surede_keser(): void
    {
        $sunucu = stream_socket_server('tcp://127.0.0.1:0');
        [, $port] = explode(':', stream_socket_get_name($sunucu, false));

        $akis = OsUpdateShell::soket('127.0.0.1', (int) $port, 5, 45);

        $this->assertSame(45000, socket_get_option(socket_import_stream($akis), SOL_TCP, 18));

        fclose($akis);
        fclose($sunucu);
    }

    #[Test]
    public function baglanilamayan_soket_baglanti_kurulamadi_hatasi_verir(): void
    {
        $sunucu = stream_socket_server('tcp://127.0.0.1:0');
        [, $port] = explode(':', stream_socket_get_name($sunucu, false));
        fclose($sunucu);

        $this->expectException(RotationException::class);
        $this->expectExceptionMessage('Bağlantı kurulamadı: Connection refused');

        OsUpdateShell::soket('127.0.0.1', (int) $port, 5, 45);
    }
}
