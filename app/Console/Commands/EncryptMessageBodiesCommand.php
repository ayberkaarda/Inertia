<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * `messages.body` kolonundaki ESKİ satırları durağan şifrelemeye taşır.
 *
 * `Message::casts()` içindeki `'body' => 'encrypted'` yalnızca BUNDAN SONRA
 * yazılan satırları şifreler. Cast'in eklendiği andan önce yazılmış her satır
 * hâlâ düz metindir ve modelden okunduğunda çözülemediği için patlar. Bu komut
 * o boşluğu tek seferde kapatır.
 *
 * ------------------------------------------------------------------------
 * MODELİ ATLAMAK — bilinçli
 * ------------------------------------------------------------------------
 * Her şey `DB::table('messages')` üzerinden yapılıyor, Eloquent üzerinden
 * değil. Cast eklendikten sonra `Message::find()` düz metin bir satırı okumaya
 * çalışırken DecryptException fırlatır; yani taşınacak veriyi taşıyacak araç
 * onu okuyamaz. Query builder cast tanımaz, ham baytı verir — bu iş için
 * gereken tam olarak odur. Aynı sebeple yazma da query builder ile yapılıyor;
 * ek fayda olarak `updated_at` kolonuna dokunulmaz, çünkü bu bir içerik
 * değişikliği değil bir temsil değişikliğidir.
 *
 * ------------------------------------------------------------------------
 * İDEMPOTENTLİK — neden MAC doğrulaması, neden zarf sezgisi TEK BAŞINA değil
 * ------------------------------------------------------------------------
 * Komutun iki kez çalıştırılınca ÇİFT ŞİFRELEMEMESİ gerekir. Bir satırın zaten
 * şifreli olduğunu anlamanın iki yolu var:
 *
 *  1. ZARF SEZGİSİ: değeri base64 çöz, JSON çöz, `iv`/`value`/`mac`
 *     anahtarlarına bak. UCUZ, ama KANIT DEĞİL. Bu sadece "Laravel zarfına
 *     BENZİYOR" der. Bir kullanıcının gönderdiği düz metin de tesadüfen bu
 *     şekle sokulabilir (yapay ama mümkün), ve daha önemlisi zarf sezgisi
 *     ciphertext'in BİZİM anahtarımızla mı yazıldığını söylemez.
 *
 *  2. ÇÖZME DENEMESİ: `Crypt::decryptString()`. Laravel zarfı MAC'lidir;
 *     çözme başarılıysa değer gerçekten `APP_KEY` (veya `APP_PREVIOUS_KEYS`)
 *     altında yazılmış, GEÇERLİ ve OKUNABİLİR bir ciphertext'tir. Yanlış
 *     pozitif için HMAC-SHA256 sahteciliği gerekir; pratikte imkânsız.
 *
 * SEÇİM: (2) birincil testtir — tespit "şuna benziyor" değil "çözebiliyorum"
 * anlamına gelsin diye. Ama (1) atılmadı, ROL DEĞİŞTİRDİ: artık bir güvenlik
 * ağı. Çözülemeyen ama zarfa benzeyen bir satır, "düz metin" değil "BENİM
 * ANAHTARIMLA OKUNAMAYAN CIPHERTEXT" demektir — yanlış `APP_KEY`, eksik
 * `APP_PREVIOUS_KEYS` ya da yarım kalmış bir rotasyon. Böyle bir satırı düz
 * metin sanıp şifrelemek, kurtarılabilir bir kaydı iki katmanın altına
 * gömerdi. Komut o satıra DOKUNMAZ ve hiçbir şey yazmadan durur.
 *
 * ------------------------------------------------------------------------
 * İKİ GEÇİŞ
 * ------------------------------------------------------------------------
 * Önce tüm tablo SALT OKUNUR taranır ve sınıflandırılır; ancak tarama temizse
 * ve operatör onayladıysa yazma geçişi başlar. Sebep yukarıdaki güvenlik ağı:
 * "önce tara, sonra yaz", şüpheli bir satır tabloda ilerledikçe ortaya
 * çıktığında yarısı yazılmış bir tablo bırakmamayı garanti eder. `--dry-run`
 * yalnızca birinci geçiştir.
 */
class EncryptMessageBodiesCommand extends Command
{
    protected $signature = 'messages:encrypt-bodies
                            {--chunk=500 : Tek seferde islenecek satir sayisi}
                            {--dry-run : Yalnizca tara ve raporla, hicbir sey yazma}
                            {--force : Onay sorusunu atla (CI / script)}';

    protected $description = 'messages.body kolonundaki duz metin satirlari tek seferlik olarak APP_KEY ile sifreler (idempotent).';

    public function handle(): int
    {
        $chunk = max(1, (int) $this->option('chunk'));

        $this->components->info('messages.body taranıyor...');

        $scan = $this->scan($chunk);

        $this->table(
            ['durum', 'satır'],
            [
                ['zaten şifreli (MAC doğrulandı)', $scan['encrypted']],
                ['düz metin (şifrelenecek)', $scan['plaintext']],
                ['ÇÖZÜLEMEYEN ZARF (dokunulmayacak)', $scan['undecryptable']],
                ['toplam', $scan['total']],
            ]
        );

        if ($scan['undecryptable'] > 0) {
            $this->components->error(
                $scan['undecryptable'].' satır Laravel şifreleme zarfına benziyor ama mevcut '
                .'anahtarlarla ÇÖZÜLEMİYOR. Bunlar düz metin değil; yanlış bir APP_KEY, eksik bir '
                .'APP_PREVIOUS_KEYS girdisi ya da yarım kalmış bir anahtar rotasyonu işareti. '
                .'Şifrelemek onları kurtarılamaz hale getirirdi.'
            );
            $this->line('  İlk şüpheli id değerleri: '.$scan['undecryptable_ids']->implode(', '));
            $this->newLine();
            $this->line('  Doğru anahtarı .env dosyasındaki APP_KEY veya APP_PREVIOUS_KEYS içine ekleyip');
            $this->line('  tekrar çalıştırın. Hiçbir satır DEĞİŞTİRİLMEDİ.');

            return self::FAILURE;
        }

        if ($scan['plaintext'] === 0) {
            $this->components->info('Şifrelenecek düz metin satır yok. Yapacak bir şey yok.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->components->warn('--dry-run: hiçbir satır yazılmadı.');

            return self::SUCCESS;
        }

        if (! $this->confirmed($scan['plaintext'])) {
            $this->components->warn('İptal edildi. Hiçbir satır değiştirilmedi.');

            return self::FAILURE;
        }

        $written = $this->encrypt($chunk);

        $this->components->info($written.' satır şifrelendi.');
        $this->line('  Komut idempotenttir: tekrar çalıştırıldığında bu satırları');
        $this->line('  "zaten şifreli" olarak tanır ve üzerine ikinci bir katman koymaz.');

        return self::SUCCESS;
    }

    /**
     * Salt okunur sınıflandırma geçişi.
     *
     * @return array{total: int, encrypted: int, plaintext: int, undecryptable: int, undecryptable_ids: \Illuminate\Support\Collection<int, int>}
     */
    private function scan(int $chunk): array
    {
        $total = 0;
        $encrypted = 0;
        $plaintext = 0;
        $undecryptable = 0;

        /** @var \Illuminate\Support\Collection<int, int> $suspectIds */
        $suspectIds = new Collection;

        DB::table('messages')
            ->select('id', 'body')
            ->orderBy('id')
            ->chunkById($chunk, function (Collection $rows) use (&$total, &$encrypted, &$plaintext, &$undecryptable, $suspectIds): void {
                foreach ($rows as $row) {
                    $total++;
                    $body = (string) $row->body;

                    if ($this->isDecryptable($body)) {
                        $encrypted++;

                        continue;
                    }

                    if ($this->looksLikeEnvelope($body)) {
                        $undecryptable++;

                        if ($suspectIds->count() < 10) {
                            $suspectIds->push((int) $row->id);
                        }

                        continue;
                    }

                    $plaintext++;
                }
            });

        return [
            'total' => $total,
            'encrypted' => $encrypted,
            'plaintext' => $plaintext,
            'undecryptable' => $undecryptable,
            'undecryptable_ids' => $suspectIds,
        ];
    }

    /**
     * Yazma geçişi. Satırlar yeniden sınıflandırılır (ucuz) — böylece bellekte
     * bir id listesi taşımaya gerek kalmaz.
     */
    private function encrypt(int $chunk): int
    {
        $written = 0;

        DB::table('messages')
            ->select('id', 'body')
            ->orderBy('id')
            ->chunkById($chunk, function (Collection $rows) use (&$written): void {
                $updates = [];

                foreach ($rows as $row) {
                    $body = (string) $row->body;

                    if ($this->isDecryptable($body) || $this->looksLikeEnvelope($body)) {
                        continue;
                    }

                    $cipher = Crypt::encryptString($body);

                    // Yazmadan önce geri oku: zarfın gerçekten çözüldüğünden ve
                    // aynı baytları verdiğinden emin olmadan kolonu ezmeyiz.
                    if (Crypt::decryptString($cipher) !== $body) {
                        throw new RuntimeException("messages.body id={$row->id}: şifreleme round-trip doğrulaması başarısız; yazma iptal edildi.");
                    }

                    $updates[(int) $row->id] = $cipher;
                }

                if ($updates === []) {
                    return;
                }

                DB::transaction(function () use ($updates, &$written): void {
                    foreach ($updates as $id => $cipher) {
                        // Query builder üzerinden: cast yok, `updated_at`
                        // kolonuna dokunulmuyor.
                        $written += DB::table('messages')->where('id', $id)->update(['body' => $cipher]);
                    }
                });
            });

        return $written;
    }

    /**
     * KANIT: değer, mevcut anahtar kümesi altında yazılmış geçerli bir Laravel
     * ciphertext'i mi? MAC doğrulandığı için "benziyor" değil "çözülüyor" der.
     */
    private function isDecryptable(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * SEZGİ: değer Laravel şifreleme zarfının ŞEKLİNE sahip mi? Tek başına
     * kanıt değil; yalnızca `isDecryptable()` başarısız olduktan sonra, "bu düz
     * metin değil, benim anahtarımla okunamayan bir ciphertext" ayrımı için
     * kullanılır.
     */
    private function looksLikeEnvelope(string $value): bool
    {
        $json = base64_decode($value, true);

        if ($json === false) {
            return false;
        }

        $payload = json_decode($json, true);

        return is_array($payload)
            && isset($payload['iv'], $payload['value'], $payload['mac'])
            && is_string($payload['iv'])
            && is_string($payload['value'])
            && is_string($payload['mac'])
            && base64_decode($payload['iv'], true) !== false;
    }

    /**
     * GERİ DÖNÜŞÜ YOK: kolonun eski hali üzerine yazılıyor, hiçbir yerde
     * saklanmıyor. Bir şey ters giderse geri dönüş yolu yalnızca bir yedektir —
     * bu yüzden soru "emin misin" değil, "yedeğin VAR MI".
     */
    private function confirmed(int $rows): bool
    {
        if ($this->option('force')) {
            return true;
        }

        $this->newLine();
        $this->components->warn('BU İŞLEM GERİ ALINAMAZ.');
        $this->line("  {$rows} satırın `body` değeri ciphertext ile ÜZERİNE YAZILACAK.");
        $this->line('  Düz metin hiçbir yerde saklanmıyor; geri dönüş yolu yalnızca bir yedektir.');
        $this->line('  Ayrıca APP_KEY kaybı bu satırları KALICI olarak okunamaz yapar');
        $this->line('  (anahtar yedekleme ve rotasyon: e2e/README.md).');
        $this->newLine();

        return $this->confirm('Bu veritabanının GÜNCEL bir yedeği var mı ve devam edilsin mi?', false);
    }
}
