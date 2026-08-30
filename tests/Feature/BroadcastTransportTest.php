<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * "Ekranda duran güvenlik iddiası, taşımanın gerçek hali olsun" turunun bekçisi.
 *
 * Ölçülen sorun şuydu: sohbet odasının üst barındaki rozet SABİT "TLS Secured"
 * yazıyordu, ama gerçek zamanlı yol TLS değildi ve olamazdı — tarayıcı sayfadan
 * bağımsız ikinci bir adrese (ws://localhost:8080) bağlanıyor, şemasını ayrı bir
 * env değişkeninden alıyordu ve nginx Reverb'i hiç proxy'lemiyordu. Yani
 * iddiayı doğrulayacak bir mekanizma yoktu; iddia yalnızca JSX'te bir dizeydi.
 *
 * Düzeltme üç parçalı ve ÜÇÜ DE gerekli — biri geri alınırsa rozet sessizce
 * yeniden yalan söyler:
 *
 *   1. nginx, websocket'i uygulamanın kendi origin'i altından (/app/) proxy'ler.
 *   2. İstemci host'u ve şemayı window.location'dan türetir, sabit bir porta
 *      bağlanmaz.
 *   3. Rozet, taşımanın ölçülen halini gösterir; hiçbir dalda sabit değildir.
 *
 * Bu dosya o üç parçanın yerinde durduğunu KAYNAK ÜZERİNDEN doğrular
 * (MetricHonestyTest ile aynı desen). Davranışsal kanıt vitest tarafında
 * (Room.test.jsx) ve tarayıcıda; buradaki testlerin işi, o davranışı mümkün
 * kılan yapılandırmanın geri alınmasını fark ettirmek — çünkü nginx.conf'u
 * bozmak hiçbir birim testini kırmaz.
 */
class BroadcastTransportTest extends TestCase
{
    private function source(string $relativePath): string
    {
        $path = base_path($relativePath);
        $this->assertFileExists($path, "{$relativePath} bulunamadı.");

        return (string) file_get_contents($path);
    }

    /**
     * Bir i18n paketini diziye çözer. Faz 7'den sonra ekranda görünen
     * metinler JSX'te değil bu paketlerde durduğu için, kaynak üzerinden
     * kurulan iddiaların ikinci yarısı buradan doğrulanmak zorunda.
     *
     * @return array<string, mixed>
     */
    private function localeBundle(string $locale, string $namespace): array
    {
        $relativePath = "resources/js/i18n/locales/{$locale}/{$namespace}.json";
        $decoded = json_decode($this->source($relativePath), true);

        $this->assertIsArray(
            $decoded,
            "{$relativePath} geçerli bir JSON nesnesine çözülmüyor; çeviri paketi okunamıyor."
        );

        return $decoded;
    }

    /**
     * Yorum satırlarını atar. "Bu ayarı GERİ EKLEME" diyen bir yorumun,
     * o ayarın varlığını arayan bir iddiayı geçirmesini engeller.
     */
    private function withoutComments(string $source, string $commentToken = '#'): string
    {
        $lines = preg_split('/\R/', $source) ?: [];

        $kept = array_filter(
            $lines,
            static fn (string $line): bool => ! str_starts_with(ltrim($line), $commentToken)
        );

        return implode("\n", $kept);
    }

    // ------------------------------------------------------------------
    // 1. nginx: websocket aynı origin üzerinden proxy'leniyor
    // ------------------------------------------------------------------

    public function test_nginx_proxies_the_reverb_websocket_under_the_app_origin(): void
    {
        $conf = $this->withoutComments($this->source('docker/nginx/default.conf'));

        // Reverb'in soket rotası GET /app/{appKey}. `^~` olmadan blok, aynı
        // dosyadaki `\.php$` regex location'ına yenilebilir ve el sıkışma
        // fastcgi'ye gider — Reverb çökmüş gibi görünen bir hata.
        $this->assertStringContainsString(
            'location ^~ /app/ {',
            $conf,
            'Reverb websocket rotası (/app/) uygulamanın origin\'i altından proxy\'lenmiyor.'
        );

        $this->assertStringContainsString('proxy_pass $reverb_upstream;', $conf);

        // 101 Switching Protocols HTTP/1.0'da yok; Upgrade/Connection ise
        // hop-by-hop, yani açıkça yeniden set edilmezse nginx onları düşürür.
        $this->assertStringContainsString('proxy_http_version 1.1;', $conf);
        $this->assertMatchesRegularExpression(
            '/proxy_set_header\s+Upgrade\s+\$http_upgrade;/',
            $conf,
            'Upgrade başlığı iletilmiyor: el sıkışma 101 yerine 200 döner.'
        );
        $this->assertMatchesRegularExpression(
            '/proxy_set_header\s+Connection\s+\$connection_upgrade;/',
            $conf,
            'Connection başlığı $connection_upgrade map\'inden gelmeli.'
        );
        $this->assertStringContainsString('map $http_upgrade $connection_upgrade {', $conf);

        // Uzun ömürlü bağlantı: varsayılan 60s okuma zaman aşımı her boştaki
        // sohbet odasını düşürürdü. Reverb'in kendi ping/timeout'u 60/30s.
        $this->assertMatchesRegularExpression(
            '/proxy_read_timeout\s+(\d+)s;/',
            $conf,
            'Websocket bloğunda okuma zaman aşımı belirtilmemiş.'
        );
        preg_match_all('/proxy_read_timeout\s+(\d+)s;/', $conf, $timeouts);
        $this->assertNotEmpty($timeouts[1]);
        $this->assertGreaterThanOrEqual(
            300,
            (int) $timeouts[1][0],
            'Websocket okuma zaman aşımı, Reverb\'in ping aralığının çok üstünde olmalı.'
        );
    }

    public function test_the_websocket_upstream_is_resolved_at_runtime_like_the_php_one(): void
    {
        $conf = $this->withoutComments($this->source('docker/nginx/default.conf'));

        // Literal bir `proxy_pass http://reverb:8080;` config yüklenirken BİR
        // KEZ çözülür; konteyner yeniden yaratılınca nginx ölü IP'yi dener.
        // Değişken + resolver, php-fpm upstream'i için zaten uygulanmış olan
        // düzeltmenin aynısı.
        $this->assertStringContainsString('set $reverb_upstream http://reverb:8080;', $conf);
        $this->assertStringNotContainsString('proxy_pass http://reverb', $conf);

        $this->assertSame(
            2,
            substr_count($conf, 'resolver 127.0.0.11 valid=10s ipv6=off;'),
            'Hem fastcgi hem websocket upstream\'i Docker DNS ile çalışma zamanında çözülmeli.'
        );

        // php-fpm için yapılan orijinal düzeltme yerinde mi.
        $this->assertStringContainsString('set $php_upstream app:9000;', $conf);
        $this->assertStringContainsString('fastcgi_pass $php_upstream;', $conf);
    }

    // ------------------------------------------------------------------
    // 2. İstemci: taşıma sayfanın origin'inden türetiliyor
    // ------------------------------------------------------------------

    public function test_the_browser_derives_the_socket_from_the_page_origin(): void
    {
        $bootstrap = $this->source('resources/js/bootstrap.js');

        $this->assertStringContainsString(
            'window.location.protocol',
            $bootstrap,
            'Soketin şeması sayfanın protokolünden türetilmiyor.'
        );
        $this->assertStringContainsString('window.location.hostname', $bootstrap);
        $this->assertStringContainsString('window.location.port', $bootstrap);

        // Eski hal: `wsPort: import.meta.env.VITE_REVERB_PORT ?? 8080` — env
        // yoksa tarayıcıyı sabit olarak 8080'e gönderiyordu.
        $this->assertStringNotContainsString(
            '?? 8080',
            $bootstrap,
            'İstemci hâlâ sabit 8080 portuna düşüyor; aynı origin varsayılanı bozulmuş.'
        );

        // Yapılandırılabilirlik KALDIRILMADI: ayrı host seçeneği duruyor.
        $this->assertStringContainsString('VITE_REVERB_HOST', $bootstrap);
        $this->assertStringContainsString('VITE_REVERB_SCHEME', $bootstrap);
    }

    public function test_the_shipped_env_example_defaults_the_browser_to_the_same_origin(): void
    {
        $example = $this->source('.env.example');

        // Soket anahtarı hâlâ gerekli.
        $this->assertMatchesRegularExpression(
            '/^VITE_REVERB_APP_KEY=/m',
            $example
        );

        // Host/port/scheme ise AKTİF olarak tanımlanmamalı: tanımlıyken vite
        // onları pakete gömer ve tarayıcı yine ayrı bir adrese gider.
        foreach (['VITE_REVERB_HOST', 'VITE_REVERB_PORT', 'VITE_REVERB_SCHEME'] as $key) {
            $this->assertDoesNotMatchRegularExpression(
                '/^'.$key.'=\S/m',
                $example,
                "{$key} .env.example'da aktif olarak ayarlanmış; tarayıcının varsayılanı artık aynı origin olmalı."
            );
        }
    }

    // ------------------------------------------------------------------
    // 3. Rozet: iddia ölçüme bağlı
    // ------------------------------------------------------------------

    public function test_the_room_badge_is_derived_from_the_measured_transport(): void
    {
        $room = $this->source('resources/js/Pages/Chat/Room.jsx');

        $this->assertStringContainsString(
            'realtimeTransportIsTls',
            $room,
            'Rozet, taşımayı ölçen yardımcıyı kullanmıyor.'
        );

        // pusher-js'in kendi hesabı, yapılandırılmış niyete tercih edilmeli.
        $this->assertStringContainsString('isUsingTLS', $room);

        // Faz 7'den sonra rozetin metni JSX'te değil çeviri paketlerinde
        // duruyor; bu yüzden iddia ikiye bölündü. KAYNAK tarafında rozetin
        // hâlâ ölçülen değere göre İKİ AYRI anahtara dallandığını, PAKET
        // tarafında da o anahtarların karşılığının gerçekten iki farklı
        // durum anlattığını doğruluyoruz. Tek dallı bir rozet -- ya da iki
        // dalı aynı metne çözülen bir paket -- ölçmediği bir şeyi iddia eden
        // sabit dizeye geri dönmüş demektir.
        //
        // Desen prettier'ın satır kırmasına dayanıklı: \s zaten yeni satırı
        // da kapsıyor. Hangi anahtarın hangi dalda durduğunu sabitlemiyoruz,
        // yalnızca FARKLI olmalarını şart koşuyoruz.
        preg_match_all(
            "/transportIsTls\s*\?\s*t\(\s*'chat:room\.transport\.([A-Za-z0-9_.]+)'\s*\)\s*:\s*t\(\s*'chat:room\.transport\.([A-Za-z0-9_.]+)'\s*\)/",
            $room,
            $branches,
            PREG_SET_ORDER
        );

        $this->assertNotEmpty(
            $branches,
            'Room.jsx: rozet metni ölçülen taşımaya bağlı değil; transportIsTls üzerinden iki chat:room.transport.* anahtarına dallanan bir ifade kalmamış.'
        );

        $usedPairs = [];

        foreach ($branches as $branch) {
            $this->assertNotSame(
                $branch[1],
                $branch[2],
                "Room.jsx: transportIsTls'in iki dalı da 'chat:room.transport.{$branch[1]}' anahtarını veriyor; rozet ölçümden bağımsız tek bir metne düşmüş."
            );

            $pair = [$branch[1], $branch[2]];
            sort($pair);
            $usedPairs[] = $pair;
        }

        $this->assertContains(
            ['insecure', 'secure'],
            $usedPairs,
            'Room.jsx: rozet metni artık chat:room.transport.secure / .insecure çiftine dallanmıyor.'
        );

        // Paket tarafı, İngilizce: iki durum, iki ayrı iddia.
        $en = $this->localeBundle('en', 'chat');

        $this->assertSame(
            'TLS Secured',
            data_get($en, 'room.transport.secure'),
            "en/chat.json: room.transport.secure anahtarı 'TLS Secured' olmalı."
        );
        $this->assertSame(
            'No TLS',
            data_get($en, 'room.transport.insecure'),
            "en/chat.json: room.transport.insecure anahtarı 'No TLS' olmalı."
        );

        // Aynı dürüstlük Türkçe için de geçerli. Eski test bunu göremiyordu:
        // iki anahtar aynı metne çözülürse Türkçe kullanıcı, ölçüme bağlıymış
        // gibi duran ama iki durumda da aynı şeyi söyleyen bir rozet görür.
        $tr = $this->localeBundle('tr', 'chat');
        $trSecure = data_get($tr, 'room.transport.secure');
        $trInsecure = data_get($tr, 'room.transport.insecure');

        $this->assertIsString(
            $trSecure,
            'tr/chat.json: room.transport.secure anahtarı yok ya da metin değil.'
        );
        $this->assertIsString(
            $trInsecure,
            'tr/chat.json: room.transport.insecure anahtarı yok ya da metin değil.'
        );
        $this->assertNotSame(
            '',
            trim($trSecure),
            'tr/chat.json: room.transport.secure boş; TLS dalının Türkçe karşılığı yok.'
        );
        $this->assertNotSame(
            '',
            trim($trInsecure),
            'tr/chat.json: room.transport.insecure boş; TLS olmayan dalın Türkçe karşılığı yok.'
        );
        $this->assertNotSame(
            $trSecure,
            $trInsecure,
            'tr/chat.json: room.transport.secure ve room.transport.insecure aynı metin; Türkçe rozet iki durumu ayırt etmiyor.'
        );

        // Faz 0.5'te düşürülen fazla iddia geri gelmemeli.
        $this->assertStringNotContainsString('>Encrypted<', $room);
    }
}
