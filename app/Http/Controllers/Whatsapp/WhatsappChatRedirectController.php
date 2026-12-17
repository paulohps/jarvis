<?php

namespace App\Http\Controllers\Whatsapp;

use App\Http\Controllers\Controller;
use App\Models\WhatsappTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /whatsapp/chat?chat=wtgt_…`: the address of the former WhatsApp chat
 * screen, still in the links of notifications, e-mails and pushes (and the
 * apps' deep links). WhatsApp chats are on the chat screen now: it opens
 * there, on the conversation of that chat when it is one of the user's.
 */
final class WhatsappChatRedirectController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $chatId = $request->query('chat');

        $target = is_string($chatId) && $chatId !== ''
            ? WhatsappTarget::query()
                ->where('friendly_id', $chatId)
                ->whereHas('account', fn (Builder $query) => $query->where('user_id', $request->user()?->id))
                ->with('conversation')
                ->first()
            : null;

        return redirect()->route('chats.chat', array_filter(['conversation' => $target?->conversation?->friendly_id]));
    }
}
