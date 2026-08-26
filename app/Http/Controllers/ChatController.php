<?php

namespace App\Http\Controllers;

use App\Events\MessageSent;
use App\Events\MessagesRead;
use App\Events\NewNotification;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class ChatController extends Controller
{
    // 🌟 INBOX SAYFASI
    public function index()
    {
        $userId = Auth::id();

        $conversations = Conversation::where('user_one_id', $userId)
            ->orWhere('user_two_id', $userId)
            ->with(['userOne', 'userTwo', 'messages' => function ($query) {
                $query->latest()->limit(1);
            }])
            ->get()
            ->map(function ($conv) use ($userId) {
                $otherUser = $conv->user_one_id === $userId ? $conv->userTwo : $conv->userOne;
                $lastMessage = $conv->messages->first();

                return [
                    'id' => $conv->id,
                    'other_user' => [
                        'id' => $otherUser->id,
                        'name' => $otherUser->name,
                        'avatar' => $otherUser->avatar,
                    ],
                    'last_message' => $lastMessage ? $lastMessage->body : 'No messages yet...',
                    // Ham UTC damgası; göreli/yerel gösterim istemcide, kullanıcının
                    // saat diliminde yapılır (resources/js/utils/datetime.js).
                    'last_message_at' => $lastMessage ? $lastMessage->created_at->toISOString() : null,
                ];
            });

        return Inertia::render('Chat/Inbox', [
            'conversations' => $conversations,
        ]);
    }

    // 🌟 SOHBET ODASI
    public function show(User $receiver)
    {
        $userId = Auth::id();

        $conversation = Conversation::where(function ($query) use ($userId, $receiver) {
            $query->where('user_one_id', $userId)->where('user_two_id', $receiver->id);
        })->orWhere(function ($query) use ($userId, $receiver) {
            $query->where('user_one_id', $receiver->id)->where('user_two_id', $userId);
        })->first();

        if (! $conversation) {
            $conversation = Conversation::create([
                'user_one_id' => $userId,
                'user_two_id' => $receiver->id,
            ]);
        }

        // 🌟 OKUNDU İŞARETLEME BURADA YAPILMAZ — bilinçli.
        //
        // Eskiden bu metot mesajları okundu işaretleyip MessagesRead yayını yapıyordu.
        // Room.jsx da mount'ta POST /chat/{id}/read çağırıyordu: aynı iş iki kez,
        // iki ayrı yayın. Sorumluluk tek bir yere, `markAsRead()`'e verildi
        // (gerekçe o metodun başındaki nota bak).
        //
        // 🌟 Mesajlar sunucuda formatlanmaz. created_at zaten UTC ISO 8601 olarak
        // serileşiyor; saat gösterimini istemci kullanıcının saat diliminde yapar.
        $messages = $conversation->messages()->with('sender')->get();

        return Inertia::render('Chat/Room', [
            'conversation' => $conversation,
            'messages' => $messages,
            'receiver' => $receiver,
            'currentUser' => Auth::user(),
        ]);
    }

    // 🌟 OKUNDU BİLGİSİNİN TEK SAHİBİ
    //
    // Neden sunucu değil de istemci tetikliyor?
    // "Okundu" bir GÖRÜNTÜLENME olayıdır, bir HTTP GET değil. `show()` HTML'i
    // ürettiği anda işaretlemek; prefetch'i, arka plan sekmesini, link önizleme
    // botunu ve hızlıca kapatılan sayfayı da "okundu" sayardı. Odanın gerçekten
    // ekranda olduğunu yalnızca istemci bilir; üstelik oda açıkken gelen yeni
    // mesajlar için zaten istemci tetiklemek zorunda. İki tetikleyici yerine tek
    // tetikleyici: tek UPDATE, tek yayın, tek yetki kapısı (markAsRead policy'si).
    //
    // Yayın yalnızca GERÇEKTEN bir şey değiştiyse yapılır. `update()` etkilenen
    // satır sayısını döndürür; 0 ise okunacak yeni bir şey yoktu ve karşı tarafa
    // yollanacak bir haber de yok. İstemci debounce'una rağmen geçen fazladan
    // istekler böylece yayına dönüşmez.
    public function markAsRead(Conversation $conversation)
    {
        Gate::authorize('markAsRead', $conversation);

        $userId = Auth::id();

        // Saniyeye yuvarlıyoruz: `read_at` kolonu saniye hassasiyetinde
        // (timestamp). Yuvarlamazsak istemciye yayınlanan damga mikrosaniye
        // taşır ama veritabanındaki değer taşımaz; aynı okuma iki farklı damga
        // olarak görünür. Tek gerçek olsun diye ikisi de aynı değer.
        $readAt = now()->startOfSecond();

        // Toplu tek UPDATE — satır sayısından bağımsız olarak tek sorgu.
        $updated = Message::where('conversation_id', $conversation->id)
            ->where('sender_id', '!=', $userId)
            ->whereNull('read_at')
            ->update(['read_at' => $readAt]);

        if ($updated === 0) {
            return response()->json([
                'success' => true,
                'updated' => 0,
                'read_at' => null,
            ]);
        }

        // Damgayı olayın içinde taşıyoruz: karşı tarafın istemcisi kendi saatiyle
        // bir "okundu" zamanı uydurmak zorunda kalmasın, veritabanına yazılan
        // gerçek değeri kullansın.
        broadcast(new MessagesRead($conversation->id, $userId, $readAt->toISOString()))->toOthers();

        return response()->json([
            'success' => true,
            'updated' => $updated,
            // Ham UTC damgası; formatlama istemcide.
            'read_at' => $readAt->toISOString(),
        ]);
    }

    // 🌟 MESAJ GÖNDERME
    public function store(Request $request, Conversation $conversation)
    {
        Gate::authorize('sendMessage', $conversation);

        $userId = Auth::id();

        $request->validate(['body' => 'required|string|max:5000']);

        $message = $conversation->messages()->create([
            'sender_id' => $userId,
            'body' => $request->body,
            'read_at' => null,
        ]);

        $message->load('sender');
        $message->read_at = null;

        broadcast(new MessageSent($message))->toOthers();

        $receiverId = $conversation->user_one_id === $userId ? $conversation->user_two_id : $conversation->user_one_id;
        $notificationData = json_encode([
            'text' => Auth::user()->name.' sent you a message.',
            'link' => '/chat/'.$userId,
        ]);

        $notification = Notification::create([
            'user_id' => $receiverId,
            'type' => 'message',
            'message' => $notificationData,
        ]);

        broadcast(new NewNotification($notification))->toOthers();

        return response()->json([
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'sender_id' => $message->sender_id,
            'body' => $message->body,
            'read_at' => null,
            // Ham UTC damgası; formatlama istemcide.
            'created_at' => $message->created_at->toISOString(),
            'sender' => $message->sender,
        ]);
    }
}
