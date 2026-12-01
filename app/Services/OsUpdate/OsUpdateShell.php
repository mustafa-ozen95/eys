<?php

declare(strict_types=1);

namespace App\Services\OsUpdate;

use App\Models\Credential;
use App\Services\Rotation\Drivers\Concerns\ConnectsOverSsh;
use App\Services\Rotation\RotationException;
use phpseclib3\Net\SSH2;

/**
 * Kaydın kendi SSH kimliğiyle makinede root betiği çalıştırır.
 *
 * Taşıma, parola döndürmenin taşımasıyla AYNI (ConnectsOverSsh): istem
 * görülmeden parola yazılmaz, çıkış kodu komutun kendisinden okunur, sudo
 * parolası komut satırına değil standart girdiye gider
 * (bkz. .ai/rules/remote-command.md).
 *
 * Çıktıdaki parola yankısı DÖNMEDEN silinir: PTY açıkken yazdığımız her şey
 * geri yankılanıyor.
 */
class OsUpdateShell
{
    use ConnectsOverSsh;

    /** Bağlantı kurma süresi; komut süresi ayrıca verilir. */
    private const BAGLANTI_SURESI = 20;

    /** Sessiz bağlantıda yoklama aralığı (saniye); bkz. calistir. */
    private const CANLI_TUT = 30;

    /** Yanıtsız kalan yoklamadan sonra bağlantının ölü sayıldığı süre (saniye); bkz. sshNesnesi. */
    private const KOPUK_SURESI = 45;

    /** Linux TCP_USER_TIMEOUT (linux/tcp.h); PHP sabit olarak tanımlamıyor. */
    private const TCP_USER_TIMEOUT = 18;

    protected function defaultPort(): int
    {
        return 22;
    }

    /** RDP ile kaydedilmiş Linux makinede kaydın portu RDP'nindir (bkz. OsUpdateTargets::sshPort). */
    protected function connectPort(Credential $credential): int
    {
        return OsUpdateTargets::sshPort($credential);
    }

    /**
     * SESSİZCE KAYBOLAN MAKİNE ~75 SN'DE ANLAŞILIR, 15 DK'DA DEĞİL.
     *
     * Canlı tutma yoklaması tek başına yetmiyor (gerçek sshd ile ölçüldü):
     * makine kapanıp geri gelmezse yoklamaya ne yanıt ne ret gelir; çekirdek
     * yanıtsız paketi tcp_retries2 (15) kez yeniden dener ve bağlantı ancak
     * ~15 dk sonra düşer — o arada okuma komut süresi dolana dek bekliyordu.
     * phpseclib'in ping()'i de yardım etmiyor: ölü bağlantıda `true` döndü.
     *
     * Soket bu yüzden burada açılır ve TCP_USER_TIMEOUT verilir: gönderilen
     * veri (yoklama) KOPUK_SURESI içinde onaylanmazsa çekirdek bağlantıyı
     * keser, phpseclib ConnectionClosedException fırlatır, execute() onu
     * "bağlantı koptu" yapar. Ayakta olan makinenin çekirdeği paketi sshd
     * meşgul olsa da hemen onaylar; kurulumun sessiz geçen uzun adımları
     * bundan etkilenmez.
     */
    protected function sshNesnesi(Credential $credential): SSH2
    {
        $port = $this->connectPort($credential);

        return new SSH2(
            self::soket((string) $credential->host, $port, self::BAGLANTI_SURESI, self::KOPUK_SURESI),
            $port,
            self::BAGLANTI_SURESI,
        );
    }

    /**
     * TCP_USER_TIMEOUT verilmiş açık soket.
     *
     * @return resource
     */
    public static function soket(string $host, int $port, int $baglanti, int $kopuk)
    {
        $adres = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? "[{$host}]" : $host;
        $akis = @stream_socket_client("tcp://{$adres}:{$port}", $no, $neden, $baglanti);

        if ($akis === false) {
            throw new RotationException('Bağlantı kurulamadı: '.($neden !== '' ? $neden : "hata {$no}"));
        }

        socket_set_option(socket_import_stream($akis), SOL_TCP, self::TCP_USER_TIMEOUT, $kopuk * 1000);

        return $akis;
    }

    public function calistir(Credential $credential, string $betik, int $sure, string $hata): string
    {
        $kullanici = (string) $credential->username;
        $parola = (string) $credential->password;

        $this->timeout = self::BAGLANTI_SURESI;
        $oturum = $this->open($credential, $kullanici, $parola);

        try {
            /** @var SSH2 $ssh */
            $ssh = $oturum->handle;
            $ssh->setTimeout($sure);
            /*
             * Sessiz geçen her CANLI_TUT saniyede bir yoklama paketi. Makine
             * kurulum sürerken yeniden başlarsa eski bağlantının yanıtı
             * hiç gelmez; panel komut süresi dolana dek (kurulumda ~16 dk)
             * bekliyor, sıradaki makineler de onunla bekliyordu
             * (19.11.2026, NS1). Yeniden açılan makine yoklamayı
             * reddeder, bağlantının koptuğu hemen anlaşılır; hiç açılmayan
             * makinede yoklamanın yanıtsız kalması soketin TCP_USER_TIMEOUT'una
             * takılır (bkz. sshNesnesi).
             */
            $ssh->setKeepAlive(self::CANLI_TUT);

            $cikti = $kullanici === 'root'
                ? $this->execute($oturum, 'sh -c '.escapeshellarg($betik), $hata)
                : $this->execute(
                    $oturum,
                    'sudo -n sh -c '.escapeshellarg($betik),
                    $hata,
                    '',
                    $this->sudoPrelude(),
                    $parola."\n",
                );
        } finally {
            $oturum->close();
        }

        $kucuk = strtolower($cikti);

        if (str_contains($kucuk, 'sorry, try again') || str_contains($kucuk, 'a password is required')) {
            throw new RotationException($hata.' Yükseltme (sudo) parolası kabul edilmedi.');
        }

        return $parola === '' ? $cikti : str_replace($parola, '***', $cikti);
    }
}
