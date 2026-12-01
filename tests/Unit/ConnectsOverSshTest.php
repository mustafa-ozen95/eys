<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Rotation\ConnectionLostException;
use App\Services\Rotation\Drivers\Concerns\ConnectsOverSsh;
use App\Services\Rotation\RotationException;
use App\Services\Rotation\RotationSession;
use phpseclib3\Exception\ConnectionClosedException;
use phpseclib3\Net\SSH2;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Komut sürerken kopan bağlantı RotationException olur, phpseclib'in kendi
 * istisnası olarak yukarı kaçmaz (19.11.2026 01:42, NS1: güncelleme işi
 * yakalanmamış ConnectionClosedException ile düştü).
 *
 * İki fırlama noktası gerçek sshd ile üretildi:
 *  - okuma sürerken makine kapanır / resetten döner → read();
 *  - okuma süresi doldu, kanal kapatılırken geri açılan makine reddeder → disablePTY().
 */
class ConnectsOverSshTest extends TestCase
{
    #[Test]
    public function okuma_surerken_kopan_baglanti_baglanti_koptu_hatasi_olur(): void
    {
        $ssh = $this->ssh();
        $ssh->method('read')->willThrowException(new ConnectionClosedException('Connection closed by server'));

        $this->beklenenKopma(fn () => $this->calistir($ssh));
    }

    #[Test]
    public function kanal_kapatilirken_kopan_baglanti_baglanti_koptu_hatasi_olur(): void
    {
        $ssh = $this->ssh();
        $ssh->method('read')->willReturn('');
        $ssh->method('disablePTY')->willThrowException(new ConnectionClosedException('Connection closed by server'));

        $this->beklenenKopma(fn () => $this->calistir($ssh));
    }

    #[Test]
    public function kopmasiz_sure_dolumu_tamamlanmadi_hatasi_olarak_kalir(): void
    {
        $ssh = $this->ssh();
        $ssh->method('read')->willReturn('');

        try {
            $this->calistir($ssh);
            $this->fail('istisna bekleniyordu');
        } catch (RotationException $e) {
            $this->assertNotInstanceOf(ConnectionLostException::class, $e, 'süre dolumu kopma sayılmaz');
            $this->assertStringContainsString('tamamlanmadı', $e->getMessage());
        }
    }

    private function beklenenKopma(callable $calistir): void
    {
        try {
            $calistir();
            $this->fail('istisna bekleniyordu');
        } catch (ConnectionLostException $e) {
            $this->assertSame('Kurulamadı: makineyle bağlantı koptu.', $e->getMessage());
            $this->assertInstanceOf(ConnectionClosedException::class, $e->getPrevious());
        }
    }

    private function ssh(): SSH2&MockObject
    {
        $ssh = $this->createMock(SSH2::class);
        $ssh->method('isConnected')->willReturn(true);

        return $ssh;
    }

    private function calistir(SSH2 $ssh): string
    {
        $tasima = new class
        {
            use ConnectsOverSsh;

            protected function defaultPort(): int
            {
                return 22;
            }

            public function dene(RotationSession $oturum): string
            {
                return $this->execute($oturum, 'true', 'Kurulamadı');
            }
        };

        return $tasima->dene(new RotationSession($ssh, 'root', 'x', static fn () => null));
    }
}
