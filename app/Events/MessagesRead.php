<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MessagesRead implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $conversationId;

    public $userId; // Mesajları o an okuyan (odaya giren) kişinin ID'si

    /**
     * Okundu damgası — ham UTC ISO 8601.
     *
     * Neden olayın içinde taşınıyor? Karşı taraf bu olayı alınca kendi
     * mesajlarını "görüldü" işaretliyor. Damgayı istemcide `new Date()` ile
     * üretmek, sunucunun veritabanına yazdığı değerden sapan bir zaman
     * gösterir (istemci saati yanlışsa, ya da ağ gecikmesi varsa). Bu yüzden
     * gerçek damga sunucudan gelir.
     */
    public $readAt;

    public function __construct($conversationId, $userId, $readAt)
    {
        $this->conversationId = $conversationId;
        $this->userId = $userId;
        $this->readAt = $readAt;
    }

    public function broadcastOn(): array
    {
        // React tarafındaki window.Echo.private(`chat.${conversation.id}`) kanalına yayın yapıyoruz
        return [
            new PrivateChannel('chat.'.$this->conversationId),
        ];
    }

    public function broadcastAs(): string
    {
        // React tarafındaki .listen('.MessagesRead') yakalayıcısı için takma isim
        return 'MessagesRead';
    }
}
