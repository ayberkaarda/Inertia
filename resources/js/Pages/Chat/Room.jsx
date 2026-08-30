import React, { useState, useEffect, useRef } from 'react';
import { Head, Link } from '@inertiajs/react';
import Sidebarheader from '@/Layouts/SidebarHeaderLayout';
import { formatTime } from '@/utils/datetime';
import axios from 'axios';
import { useTranslation } from 'react-i18next';

// Peş peşe gelen mesajlar tek bir "okundu" isteğinde birleşsin diye bekleme
// süresi. Kullanıcı için görünmez (çift tik zaten karşı tarafta belirir), ama
// sohbet hızlandığında istek sayısını N'den 1'e indirir.
const READ_DEBOUNCE_MS = 300;

/**
 * Üst bardaki taşıma rozetinin TEK doğruluk kaynağı.
 *
 * Rozet eskiden sabit "TLS Secured" yazıyordu. Yerelde bu düpedüz yanlıştı:
 * sayfa http:// üzerinden geliyor, soket ws:// ile açılıyordu ve ekranda yine
 * de TLS iddiası duruyordu. Faz 0.5 rozeti "Encrypted" -> "TLS Secured" diye
 * daraltmıştı, çünkü uçtan uca şifreleme yoktu. Bu, aynı hatanın bir kademe
 * incesi: daraltılmış iddia da doğru değildi, çünkü TLS de yoktu.
 *
 * Neden ÇALIŞMA ZAMANINDA TESPİT, neden "iddiayı daraltmak" değil:
 * Rozeti "Live"/"Realtime" gibi her ortamda doğru ama içi boş bir şeye
 * çevirmek iddiayı ucuza kurtarırdı — ve gerçekten TLS'li bir dağıtımda
 * kullanıcıya SÖYLENMESİ değerli olan tek bilgiyi çöpe atardı. Taşımanın
 * şifreli olup olmadığı, bir sohbet ekranında güvenlikle ilgili gerçek bir
 * sinyal; onu silmek yerine ÖLÇÜLEBİLİR hale getiriyoruz. Ölçüm ücretsiz:
 * pusher-js soketin TLS olup olmadığını zaten biliyor.
 *
 * Sıralama kasıtlı:
 *   1. `connection.isUsingTLS()` — pusher-js'in KENDİ hesabı. Kurulmuş
 *      soketin gerçekte wss olup olmadığını söyler; TLS-only yeniden denemede
 *      kendini günceller, yani yapılandırmanın değil BAĞLANTININ hali.
 *   2. `Echo.options.forceTLS` — pusher henüz yokken (test, SSR, Echo'nun
 *      stub'landığı durumlar) yapılandırılmış niyet. bootstrap.js bunu
 *      sayfanın kendi protokolünden türettiği için yanlış olamayacağı
 *      tek durum da bu.
 * Hiçbiri okunamıyorsa cevap "hayır"dır: rozet, kanıtlayamadığı bir şeyi
 * iddia etmeyecek.
 */
export function realtimeTransportIsTls(echo = typeof window === 'undefined' ? null : window.Echo) {
    const connection = echo?.connector?.pusher?.connection;

    if (connection && typeof connection.isUsingTLS === 'function') {
        return connection.isUsingTLS() === true;
    }

    return echo?.options?.forceTLS === true;
}

export default function Room({ auth, conversation, messages, receiver }) {
    const { t } = useTranslation();
    const [messagesList, setMessagesList] = useState(messages);
    const [newMessage, setNewMessage] = useState('');
    const messagesEndRef = useRef(null);

    // Sunucu ham UTC damgası gönderir; saatler kullanıcının saat diliminde
    // gösterilir, tercih yoksa tarayıcınınkine düşülür.
    const timeZone = auth?.user?.timezone;

    const receiverAvatar = receiver.avatar
        ? `/storage/${receiver.avatar}`
        : `https://ui-avatars.com/api/?name=${encodeURIComponent(receiver.name)}&background=1a0b2e&color=8b5cf6&bold=true&size=128`;

    // "Okundu" bildirimini tetikleyen TEK yer burası. Sunucu artık odaya
    // girildiğinde (ChatController::show) kendiliğinden işaretleme yapmıyor;
    // sayfanın gerçekten açık olduğunu yalnızca istemci bilir.
    const readTimerRef = useRef(null);

    const sendMarkAsRead = () => {
        axios.post(`/chat/${conversation.id}/read`).catch((error) => {
            console.error('Read status sync error:', error);
        });
    };

    // Trailing-edge debounce: art arda gelen mesajlarda her biri için ayrı
    // istek atmak yerine, akış duruncaya kadar bekleyip tek istek atıyoruz.
    // Sunucudaki toplu UPDATE zaten "o ana kadarki tüm okunmamışları" kapsadığı
    // için arada atlanan tetikler bilgi kaybına yol açmaz.
    const scheduleMarkAsRead = () => {
        if (readTimerRef.current !== null) {
            clearTimeout(readTimerRef.current);
        }

        readTimerRef.current = setTimeout(() => {
            readTimerRef.current = null;
            sendMarkAsRead();
        }, READ_DEBOUNCE_MS);
    };

    useEffect(() => {
        // Odaya girildiğinde: yalnızca gerçekten okunmamış bir şey varsa istek at.
        // Her açılışta koşulsuz POST atmak, sunucuda 0 satır güncelleyen boş bir
        // yazma ve karşı tarafa gereksiz bir yayın demekti.
        const hasUnreadFromPeer = messages.some(
            (msg) => msg.sender_id !== auth.user.id && !msg.read_at,
        );

        if (hasUnreadFromPeer) {
            scheduleMarkAsRead();
        }

        const channel = window.Echo.private(`chat.${conversation.id}`)
            .listen('MessageSent', (e) => {
                if (e.message.sender_id !== auth.user.id) {
                    setMessagesList((prev) => [...prev, e.message]);
                    // Oda açıkken gelen mesaj okundu sayılır — ama debounce'lu.
                    scheduleMarkAsRead();
                }
            })
            // Karşı taraf odayı okuduğunda tetiklenen sinyal
            .listen('.MessagesRead', (e) => {
                // Damga sunucudan gelir; istemci `new Date()` ile kendi saatinden
                // bir "okundu" zamanı UYDURMAZ. Beklenmedik biçimde damga
                // gelmezse hiçbir şeyi değiştirmiyoruz: yanlış bir zaman
                // göstermektense tik bir sonraki yenilemeye kadar gri kalsın.
                if (e.userId === auth.user.id || !e.readAt) {
                    return;
                }

                setMessagesList((prev) =>
                    prev.map((msg) =>
                        msg.sender_id === auth.user.id && !msg.read_at
                            ? { ...msg, read_at: e.readAt }
                            : msg,
                    ),
                );
            });

        return () => {
            // Odadan 300 ms dolmadan çıkılırsa bekleyen tetiği düşürmüyoruz:
            // mesajlar okundu, karşı taraf bunu öğrenmeli. Timer'ı iptal edip
            // isteği hemen gönderiyoruz.
            if (readTimerRef.current !== null) {
                clearTimeout(readTimerRef.current);
                readTimerRef.current = null;
                sendMarkAsRead();
            }

            window.Echo.leave(`chat.${conversation.id}`);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [conversation.id, auth.user.id]);

    useEffect(() => {
        messagesEndRef.current?.scrollIntoView({ behavior: 'smooth' });
    }, [messagesList]);

    // Rozet, soketin ANLIK halini göstermeli. İlk render'da bağlantı henüz
    // kurulmamış olabilir (o an yapılandırılmış niyet okunur) ve pusher-js
    // yeniden bağlanırken taşımayı değiştirebilir; her iki durumda da rozetin
    // bayat kalmaması için pusher'ın kendi durum olayına abone oluyoruz.
    const [transportIsTls, setTransportIsTls] = useState(() => realtimeTransportIsTls());

    useEffect(() => {
        const sync = () => setTransportIsTls(realtimeTransportIsTls());

        sync();

        const connection = window.Echo?.connector?.pusher?.connection;

        if (!connection || typeof connection.bind !== 'function') {
            return undefined;
        }

        connection.bind('state_change', sync);

        return () => {
            connection.unbind?.('state_change', sync);
        };
    }, []);

    const sendMessage = async (e) => {
        e.preventDefault();
        if (!newMessage.trim()) return;

        const tempMessage = newMessage;
        setNewMessage('');

        try {
            const response = await axios.post(`/chat/${conversation.id}/message`, {
                body: tempMessage,
            });

            const freshMessage = {
                ...response.data,
                // Backend created_at göndermezse (beklenmedik durum) anlık saati kullan.
                created_at: response.data.created_at || new Date().toISOString(),
                read_at: response.data.read_at || null, // İlk saniyede kesinlikle tek gri tik kalması için
            };

            setMessagesList((prev) => [...prev, freshMessage]);
        } catch (error) {
            console.error('Message not sent:', error);
            setNewMessage(tempMessage);
        }
    };
    return (
        <Sidebarheader pageTitle={t('chat:room.pageTitle', { name: receiver.name })}>
            <Head title={t('chat:room.headTitle', { name: receiver.name })} />

            <div className="flex flex-col h-[calc(100vh-100px)] sm:h-[calc(100vh-140px)] max-w-5xl mx-auto mt-2 sm:pb-6 pb-2">
                <div className="bg-[#160d33]/80 backdrop-blur-xl border border-purple-500/20 rounded-2xl sm:rounded-3xl shadow-2xl flex flex-col h-full overflow-hidden relative">
                    <div
                        className="absolute inset-0 opacity-5 pointer-events-none"
                        style={{
                            backgroundImage: 'radial-gradient(#a855f7 1px, transparent 1px)',
                            backgroundSize: '20px 20px',
                        }}
                    ></div>

                    {/* ÜST BAR */}
                    <div className="p-3 sm:p-4 border-b border-purple-500/20 bg-[#0f0822]/60 flex items-center justify-between relative z-10 shadow-xs">
                        <div className="flex items-center gap-3 sm:gap-6">
                            <Link
                                href="/inbox"
                                className="w-8 h-8 sm:w-10 sm:h-10 flex shrink-0 items-center justify-center rounded-full bg-white/5 text-purple-400 hover:bg-purple-600 hover:text-white transition-all shadow-[0_0_10px_rgba(168,85,247,0.1)] border border-purple-500/20"
                            >
                                <svg
                                    className="w-4 h-4 sm:w-5 sm:h-5"
                                    fill="none"
                                    stroke="currentColor"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                        strokeWidth="2.5"
                                        d="M15 19l-7-7 7-7"
                                    />
                                </svg>
                            </Link>

                            <Link
                                href={`/user-profile/${receiver.id}`}
                                className="flex items-center space-x-3 sm:space-x-4 group overflow-hidden"
                            >
                                <div className="relative shrink-0">
                                    <div className="w-9 h-9 sm:w-12 sm:h-12 rounded-xl sm:rounded-2xl bg-[#1a0b2e] flex items-center justify-center overflow-hidden border-2 border-purple-500/40 shadow-[0_0_10px_rgba(168,85,247,0.3)] transition-all">
                                        <img
                                            src={receiverAvatar}
                                            alt={receiver.name}
                                            className="w-full h-full object-cover"
                                        />
                                    </div>
                                    <div className="absolute -bottom-0.5 -right-0.5 w-2.5 h-2.5 sm:w-3.5 sm:h-3.5 bg-emerald-500 rounded-full border-2 border-[#0f0822] animate-pulse"></div>
                                </div>
                                <div className="flex flex-col min-w-0">
                                    <h2 className="font-black text-sm sm:text-base text-slate-200 tracking-wide truncate">
                                        {receiver.name}
                                    </h2>
                                    <p className="text-[9px] sm:text-[10px] text-purple-500/70 font-bold tracking-widest uppercase flex items-center gap-1">
                                        <span>{t('chat:room.profileLink')}</span> &rarr;
                                    </p>
                                </div>
                            </Link>
                        </div>

                        {/* Taşıma rozeti. Metin de renk de ÖLÇÜLEN duruma bağlı;
                            hiçbir dalda sabitlenmiş bir güvenlik iddiası yok. */}
                        <div
                            className={`flex items-center gap-2 px-2 sm:px-3 py-1.5 rounded-lg border text-[9px] sm:text-[10px] font-black tracking-widest uppercase shrink-0 ${
                                transportIsTls
                                    ? 'bg-emerald-500/10 border-emerald-500/20 text-emerald-400'
                                    : 'bg-amber-500/10 border-amber-500/20 text-amber-400'
                            }`}
                            title={
                                transportIsTls
                                    ? t('chat:room.transport.secureTitle')
                                    : t('chat:room.transport.insecureTitle')
                            }
                        >
                            <span
                                className={`w-2 h-2 rounded-full animate-ping ${
                                    transportIsTls ? 'bg-emerald-500' : 'bg-amber-500'
                                }`}
                            ></span>
                            <span>
                                {transportIsTls
                                    ? t('chat:room.transport.secure')
                                    : t('chat:room.transport.insecure')}
                            </span>
                        </div>
                    </div>

                    {/* MESAJ ALANI */}
                    <div className="flex-1 overflow-y-auto p-3 sm:p-6 space-y-4 sm:space-y-5 z-10 scrollbar-thin scrollbar-thumb-purple-500/30">
                        {messagesList.length === 0 ? (
                            <div className="flex flex-col items-center justify-center h-full text-center text-slate-500 font-mono text-xs sm:text-sm space-y-4 px-4">
                                <p>{t('chat:room.channelOpened')}</p>
                            </div>
                        ) : (
                            messagesList.map((msg) => {
                                // Üst kısımda map içinde:
                                const isMe = msg.sender_id === auth.user.id;
                                // 🌟 Sadece string veya tarih damgası varsa true say, null veya undefined ise kesinlikle false!
                                const isRead =
                                    msg.read_at !== null &&
                                    msg.read_at !== undefined &&
                                    msg.read_at !== '';

                                return (
                                    <div
                                        key={msg.id}
                                        className={`flex flex-col ${isMe ? 'items-end' : 'items-start'}`}
                                    >
                                        <div
                                            className={`max-w-[85%] sm:max-w-[75%] px-4 py-2.5 sm:px-5 sm:py-3.5 rounded-2xl text-sm md:text-base ${
                                                isMe
                                                    ? 'bg-linear-to-br from-purple-600 to-purple-800 text-white rounded-br-none shadow-[0_0_15px_rgba(147,51,234,0.3)] border border-purple-500/50'
                                                    : 'bg-white/5 text-slate-200 rounded-bl-none border border-white/10 backdrop-blur-md'
                                            }`}
                                        >
                                            <p className="wrap-break-word leading-relaxed">
                                                {msg.body}
                                            </p>
                                        </div>

                                        <span className="text-[9px] sm:text-[10px] text-slate-500 mt-1 sm:mt-1.5 font-bold tracking-widest uppercase flex items-center gap-1.5 select-none">
                                            {/* created_at ham UTC damgası. `msg.time` yalnızca
                                                geriye dönük uyum için duruyor: bu prop şeklini
                                                bekleyen çağıranlar/testler kırılmasın. */}
                                            {formatTime(msg.created_at, timeZone) || msg.time}

                                            {/* 🌟 WHATSAPP STİLİ DİNAMİK TİK SİSTEMİ */}
                                            {isMe &&
                                                (isRead ? (
                                                    // 🟣 GÖRÜLDÜ: Çift mor tik
                                                    <span className="text-purple-400 font-black tracking-tighter drop-shadow-[0_0_4px_rgba(168,85,247,0.8)] text-xs">
                                                        ✓✓
                                                    </span>
                                                ) : (
                                                    // ⚪ GÖRMEDİ: Tek gri tik
                                                    <span className="text-slate-500 font-black text-xs">
                                                        ✓
                                                    </span>
                                                ))}
                                        </span>
                                    </div>
                                );
                            })
                        )}
                        <div ref={messagesEndRef} />
                    </div>

                    {/* INPUT ALANI */}
                    <div className="p-2 sm:p-4 bg-[#0f0822]/80 border-t border-purple-500/20 z-10 backdrop-blur-md">
                        <form onSubmit={sendMessage} className="flex gap-2 sm:gap-3 items-center">
                            <input
                                type="text"
                                value={newMessage}
                                onChange={(e) => setNewMessage(e.target.value)}
                                placeholder={t('chat:room.messagePlaceholder')}
                                className="flex-1 bg-white/5 border border-white/10 text-slate-200 rounded-xl px-4 py-3 sm:px-5 sm:py-4 focus:outline-hidden focus:border-purple-500 focus:ring-1 focus:ring-purple-500 transition-all text-sm placeholder-slate-600"
                            />
                            <button
                                type="submit"
                                disabled={!newMessage.trim()}
                                className="shrink-0 bg-purple-600 hover:bg-purple-500 text-white w-12 h-11 sm:w-auto px-0 sm:px-6 py-0 sm:py-4 rounded-xl font-black text-xs uppercase tracking-widest transition-all shadow-[0_0_15px_rgba(147,51,234,0.4)] flex items-center justify-center"
                            >
                                <span className="hidden sm:inline mr-1">
                                    {t('common:actions.send')}
                                </span>
                                <svg
                                    className="w-5 h-5 sm:w-4 sm:h-4 -rotate-45 sm:rotate-0"
                                    fill="none"
                                    stroke="currentColor"
                                    viewBox="0 0 24 24"
                                >
                                    <path
                                        strokeLinecap="round"
                                        strokeLinejoin="round"
                                        strokeWidth="2"
                                        d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"
                                    />
                                </svg>
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </Sidebarheader>
    );
}
