<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChatMessage;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class ChatController extends Controller
{
    /**
     * A user may only read/post in a company channel they belong to.
     * super_admin bypasses the membership check.
     */
    private function authorizeChannel(Request $request, $companyId): void
    {
        $user = $request->user();

        if (! $user || ($user->role !== 'super_admin' && ! $user->hasCompanyAccess($companyId))) {
            throw new AccessDeniedHttpException('You do not have access to this channel.');
        }
    }

    /**
     * List user's DM conversations and company channels
     * Group by recipient/company, include last message
     */
    public function conversations()
    {
        $userId = auth()->id();

        // Get DM conversations
        $dmConversations = ChatMessage::where('sender_id', $userId)
            ->orWhere('recipient_id', $userId)
            ->selectRaw('GREATEST(sender_id, recipient_id) as user_id, LEAST(sender_id, recipient_id) as other_user_id')
            ->distinct()
            ->get()
            ->map(function ($msg) use ($userId) {
                $otherId = $msg->user_id == $userId ? $msg->other_user_id : $msg->user_id;

                return [
                    'type' => 'dm',
                    'user_id' => $otherId,
                    'user' => User::find($otherId),
                ];
            });

        // Get company channel conversations — only for companies the user can
        // access (super_admin sees all).
        $user = auth()->user();
        $companyChannels = ChatMessage::whereNotNull('company_id')
            ->whereHas('company')
            ->selectRaw('company_id')
            ->distinct()
            ->pluck('company_id');

        if ($user->role !== 'super_admin') {
            $accessible = $user->companyUsers()->pluck('company_id');
            $companyChannels = $companyChannels->intersect($accessible);
        }

        $companyConversations = $companyChannels->map(function ($companyId) {
            return [
                'type' => 'channel',
                'company_id' => $companyId,
                'company' => Company::find($companyId),
            ];
        });

        // Get last message for each conversation
        $conversations = [];

        foreach ($dmConversations as $conv) {
            $lastMessage = ChatMessage::where(function ($q) use ($userId, $conv) {
                $q->where('sender_id', $userId)
                    ->where('recipient_id', $conv['user_id']);
            })
                ->orWhere(function ($q) use ($userId, $conv) {
                    $q->where('sender_id', $conv['user_id'])
                        ->where('recipient_id', $userId);
                })
                ->latest('created_at')
                ->first();

            $conversations[] = [
                'type' => 'dm',
                'user_id' => $conv['user_id'],
                'user' => $conv['user'],
                'last_message' => $lastMessage,
            ];
        }

        foreach ($companyConversations as $conv) {
            $lastMessage = ChatMessage::where('company_id', $conv['company_id'])
                ->latest('created_at')
                ->first();

            $conversations[] = [
                'type' => 'channel',
                'company_id' => $conv['company_id'],
                'company' => $conv['company'],
                'last_message' => $lastMessage,
            ];
        }

        return response()->json($conversations);
    }

    /**
     * Get DM messages between auth user and target user
     * Ordered by created_at
     */
    public function dmThread($userId)
    {
        $authId = auth()->id();

        $messages = ChatMessage::whereNull('company_id')
            ->where(function ($outer) use ($authId, $userId) {
                $outer->where(function ($q) use ($authId, $userId) {
                    $q->where('sender_id', $authId)
                        ->where('recipient_id', $userId);
                })
                    ->orWhere(function ($q) use ($authId, $userId) {
                        $q->where('sender_id', $userId)
                            ->where('recipient_id', $authId);
                    });
            })
            ->orderBy('created_at')
            ->with('sender', 'recipient')
            ->get();

        return response()->json($messages);
    }

    /**
     * Get company channel messages
     */
    public function channelMessages(Request $request, $companyId)
    {
        $this->authorizeChannel($request, $companyId);

        $messages = ChatMessage::where('company_id', $companyId)
            ->orderBy('created_at')
            ->with('sender', 'company')
            ->paginate(50);

        return response()->json($messages);
    }

    /**
     * Send message to company channel
     */
    public function sendChannelMessage(Request $request, $companyId)
    {
        $this->authorizeChannel($request, $companyId);

        $validated = $request->validate([
            'message' => 'required|string|max:5000',
        ]);

        $chatMessage = ChatMessage::create([
            'sender_id' => auth()->id(),
            'company_id' => $companyId,
            'content' => $validated['message'],
        ]);

        return response()->json($chatMessage->load('sender', 'company'), 201);
    }
}
