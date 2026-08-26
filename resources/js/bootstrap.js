import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// 🌟 BU SATIR ÇOK ÖNEMLİ: Tarayıcının auth çerezlerini Reverb'e göndermesini sağlar
window.axios.defaults.withCredentials = true;

import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

window.Pusher = Pusher;

// =============================================================================
//  Gerçek zamanlı taşıma: VARSAYILAN OLARAK SAYFANIN KENDİ ORIGIN'İ
// =============================================================================
// Eskiden burası VITE_REVERB_HOST/PORT/SCHEME üçlüsünü doğrudan okuyordu, yani
// tarayıcı sayfadan BAĞIMSIZ ikinci bir adrese (ws://localhost:8080) bağlanıyor
// ve şemasını ayrı bir env değişkeninden alıyordu. İki sorun:
//
//   1. Şema sayfayı takip etmiyordu. https:// ile sunulan bir dağıtımda
//      VITE_REVERB_SCHEME'i http bırakmak sessizce mixed-content üretir
//      (tarayıcı ws:// soketini engeller, sohbet "sadece yenilemede" çalışır);
//      tersi de olur — TLS'siz bir yerelde https yazmak bağlantıyı hiç
//      kurdurmaz. Doğru değer, kimsenin ayarlamadığı bir yerde zaten duruyor:
//      sayfanın kendi protokolü.
//   2. İki ayrı sonlandırma noktası. TLS'in nerede bittiği iki farklı yerde
//      yapılandırılıyordu; ikisi ayrı ayrı yanlış olabilirdi.
//
// Artık soket nginx üzerinden aynı origin'in /app/ yolundan geçiyor
// (docker/nginx/default.conf). Bu yüzden şema/host/port TÜRETİLİYOR: http
// sayfa -> ws, https sayfa -> wss, her zaman, ekstra ayar olmadan.
//
// Yapılandırılabilirlik KALDIRILMADI: VITE_REVERB_HOST verilirse Reverb ayrı
// bir host'ta koşabilir. Ama bu artık bir VARSAYILAN değil, açık bir tercih.

// Vite, .env'de ADI GEÇEN ama değeri boş olan bir anahtarı '' olarak gömer;
// `??` bunu "ayarlanmış" sayıp host'u boşaltırdı. Boş dize = ayarlanmamış.
const configured = (value) =>
    typeof value === 'string' && value.trim() !== '' ? value.trim() : null;

const hostOverride = configured(import.meta.env.VITE_REVERB_HOST);
const schemeOverride = configured(import.meta.env.VITE_REVERB_SCHEME);
const portOverride = configured(import.meta.env.VITE_REVERB_PORT);

// Reverb ayrı bir host'ta değilse, sayfanın origin'ini birebir izle.
const sameOrigin = hostOverride === null;

const scheme = schemeOverride ?? (window.location.protocol === 'https:' ? 'https' : 'http');
const forceTLS = scheme === 'https';

const wsHost = hostOverride ?? window.location.hostname;

// window.location.port varsayılan portta ('' ) boştur; Number('') === 0 olduğu
// için sonda 443/80'e düşer. Host override edilmişse sayfanın portunu MİRAS
// ALMIYORUZ: başka bir makinenin portu bizimkiyle aynı olmak zorunda değil.
const wsPort =
    Number(portOverride ?? (sameOrigin ? window.location.port : '')) || (forceTLS ? 443 : 80);

window.Echo = new Echo({
    broadcaster: 'reverb',
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost,
    // Aynı origin'de ikisi de aynı porttur; pusher-js hangisini kullanacağını
    // forceTLS'e bakarak seçer, o yüzden ikisini de doldurmak gerekiyor.
    wsPort,
    wssPort: wsPort,
    forceTLS,
    enabledTransports: ['ws', 'wss'],
});
