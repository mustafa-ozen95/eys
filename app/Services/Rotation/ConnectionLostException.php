<?php

declare(strict_types=1);

namespace App\Services\Rotation;

/**
 * Bağlantı KOMUT SÜRERKEN koptu — komut başlamıştı, sonucu okunamadı.
 *
 * NEDEN AYRI BİR İSTİSNA: "bağlanılamadı" ile "komut başladı ama sonucu
 * gelmedi" aynı şey değil. İkincisinde komut makinede bitmiş ya da hâlâ
 * sürüyor olabilir: kurulum betiği setsid ile oturumdan ayrılır ve oturum
 * kopsa da çalışmaya devam eder (gerçek sshd ile denendi). Çağıran bunu
 * bilmeli; ör. güncelleme kurulumu makineyi sonra yeniden denetler.
 */
class ConnectionLostException extends RotationException {}
