<?php

namespace App\Filament\Admin\Pages;

use App\Jobs\SendMessage;
use App\Models\Message;
use App\Models\Thread;
use App\Support\ChatMessagePayload;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Carbon\Carbon;
use Cmgmyr\Messenger\Models\Participant;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\WithFileUploads;

class Chat extends Page
{
    use HasPageShield, WithFileUploads;

    private const int MAX_MESSAGE_IMAGES = 5;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected string $view = 'filament.admin.pages.chat';

    protected static ?string $navigationLabel = 'Chat';

    protected static ?string $title = 'Chat';

    public static function getNavigationBadge(): ?string
    {
        $userId = Auth::id();
        if ($userId === null) {
            return null;
        }

        $user = Auth::user();
        $isAdmin = $user && ($user->hasRole('super_admin') || $user->hasRole('admin'));

        $query = Thread::withTrashed();

        if (! $isAdmin) {
            $query->forUser($userId)
                ->whereHas('participants', function ($query) use ($userId) {
                    $query->where('user_id', $userId)
                        ->where(function ($q) {
                            $q->whereNull('last_read')
                                ->orWhereRaw('threads.updated_at > participants.last_read');
                        });
                });
        } else {
            // Admin sees all unread threads
            $query->whereDoesntHave('participants', function ($query) use ($userId) {
                $query->where('user_id', $userId)
                    ->whereNotNull('last_read')
                    ->whereRaw('threads.updated_at <= participants.last_read');
            });
        }

        $unreadCount = $query->count();

        return $unreadCount > 0 ? (string) $unreadCount : null;
    }

    // threads list & thread per page
    public $threads = [];

    public int $threadsPerPage = 10;

    public int $currentPage = 1;

    public bool $hasMoreThreads = true;

    // selected thread
    #[Locked]
    public ?int $selectedThreadId = null;

    public ?object $selectedThread = null;

    // selected thread messages
    public $messages = [];

    // messages pagination
    public int $messagesPerPage = 20;

    public int $messagesCurrentPage = 1;

    public bool $hasMoreMessages = false;

    // user input message
    public string $messageBody = '';

    public array $messageImages = [];

    public array $pendingMessageImages = [];

    // show thread list on mobile
    public bool $showThreadListOnMobile = true;

    public $cachedSelectedThread = null;

    public $cachedMessages = null;

    public string $searchTerm = '';

    public string $activeTab = 'active';

    /**
     * Check if current user is admin
     */
    private function isAdmin(): bool
    {
        $user = Auth::user();
        if (! $user) {
            return false;
        }

        return $user->hasRole('super_admin') || $user->hasRole('admin');
    }

    public function mount(): void
    {
        $this->loadThreads();

        $chatThreadId = request()->query('chat');
        if ($chatThreadId && is_numeric($chatThreadId)) {
            $threadId = (int) $chatThreadId;

            $userId = Auth::id();
            $thread = Thread::withTrashed()
                ->forUser($userId)
                ->where('threads.id', $threadId)
                ->first();
            if ($thread) {
                $this->openThread($threadId);
            }
        }
    }

    public function updatedMessageImages(): void
    {
        $remainingSlots = self::MAX_MESSAGE_IMAGES - count($this->pendingMessageImages);

        if ($remainingSlots <= 0) {
            $this->messageImages = [];

            return;
        }

        $this->pendingMessageImages = array_merge(
            $this->pendingMessageImages,
            array_slice($this->messageImages, 0, $remainingSlots),
        );

        $this->messageImages = [];
    }

    public function removePendingMessageImage(int $index): void
    {
        if (! array_key_exists($index, $this->pendingMessageImages)) {
            return;
        }

        unset($this->pendingMessageImages[$index]);
        $this->pendingMessageImages = array_values($this->pendingMessageImages);
    }

    public function clearPendingMessageImages(): void
    {
        $this->pendingMessageImages = [];
        $this->messageImages = [];
    }

    public function updatedSearchTerm(): void
    {
        $this->currentPage = 1;
        $this->hasMoreThreads = true;
        $this->threads = [];
        $this->loadThreads();

        // Dispatch event to update thread subscriptions
        $threadIds = collect($this->threads)->pluck('id')->toArray();
        $this->dispatch('filament-partner-chat:threads-updated', threadIds: $threadIds);
    }

    /**
     * Switch between active and inactive tabs
     *
     * @param  string  $tab  'active' or 'inactive'
     */
    public function switchTab(string $tab): void
    {
        if (! in_array($tab, ['active', 'inactive'])) {
            return;
        }

        $this->activeTab = $tab;
        $this->currentPage = 1;
        $this->hasMoreThreads = true;
        $this->threads = [];
        $this->selectedThreadId = null;
        $this->selectedThread = null;
        $this->messages = [];
        $this->cachedSelectedThread = null;
        $this->cachedMessages = null;
        $this->loadThreads();

        // Dispatch event to update thread subscriptions
        $threadIds = collect($this->threads)->pluck('id')->toArray();
        $this->dispatch('filament-partner-chat:threads-updated', threadIds: $threadIds);
    }

    /**
     * Load more threads when user scrolls to the bottom
     */
    public function loadMoreThreads(): void
    {
        if (! $this->hasMoreThreads) {
            return;
        }

        $this->currentPage++;
        $this->loadThreads(true);
    }

    /**
     * Load threads for the authenticated user
     *
     * @param  bool  $append  Whether to append to existing threads or replace them
     */
    private function loadThreads(bool $append = false): void
    {
        $userId = Auth::id();

        if ($userId === null) {
            if (! $append) {
                $this->threads = [];
            }

            $this->hasMoreThreads = false;

            return;
        }

        $isAdmin = $this->isAdmin();

        $query = Thread::withTrashed();

        if (! $isAdmin) {
            $query->forUserOrderByNotReadMessages($userId);
        }

        $query->with($this->threadRelations())
            ->latest('updated_at');

        // Filter by active tab
        if ($this->activeTab === 'active') {
            $query->whereNull('threads.deleted_at');
        } else {
            $query->whereNotNull('threads.deleted_at');
        }

        if (! empty(trim($this->searchTerm))) {
            $query->where(function ($q) {
                $q->where('subject', 'like', '%'.$this->searchTerm.'%')
                    ->orWhereHas('participants.user', function ($userQuery) {
                        $userQuery->where('name', 'like', '%'.$this->searchTerm.'%');
                    });
            });
        }

        $threads = $query
            ->skip(($this->currentPage - 1) * $this->threadsPerPage)
            ->take($this->threadsPerPage + 1)
            ->get();

        // check if there are more threads to load
        $this->hasMoreThreads = $threads->count() > $this->threadsPerPage;

        // if there are more threads, remove the last one
        if ($this->hasMoreThreads) {
            $threads = $threads->take($this->threadsPerPage);
        }

        $mappedThreads = $threads->map(fn (Thread $thread): object => $this->mapThread($thread, $userId));

        if ($append) {
            $this->threads = collect($this->threads)->merge($mappedThreads)->unique('id')->values()->all();
        } else {
            $this->threads = $mappedThreads->all();
        }
    }

    /**
     * Threads the current user is allowed to read and write
     */
    private function accessibleThreads(): Builder
    {
        return Thread::withTrashed()
            ->when(! $this->isAdmin(), fn (Builder $query) => $query->forUser(Auth::id()));
    }

    private function findAccessibleThread(int $threadId): ?Thread
    {
        return $this->accessibleThreads()->where('threads.id', $threadId)->first();
    }

    private function canAccessSelectedThread(): bool
    {
        return $this->selectedThreadId !== null
            && $this->findAccessibleThread($this->selectedThreadId) !== null;
    }

    /**
     * @return array<int|string, string|\Closure>
     */
    private function threadRelations(): array
    {
        return [
            'latestMessage.media',
            'participants',
            'participants.user' => function ($query) {
                $query->select('id', 'name');
            },
            'bill.event',
        ];
    }

    private function mapThread(Thread $thread, int $userId): object
    {
        $isUnread = false;
        $participant = $thread->participants->firstWhere('user_id', $userId);

        if ($participant) {
            $isUnread = $participant->last_read === null || $thread->updated_at->gt($participant->last_read);
        } elseif ($this->isAdmin()) {
            // Admin sees thread as unread if they haven't read it
            $isUnread = true;
        }

        return (object) [
            'id' => $thread->id,
            'subject' => $thread->subject,
            'updated_at' => $thread->updated_at,
            'is_unread' => $isUnread,
            'other_participants' => $thread->participants->where('user_id', '!=', $userId)->filter(fn ($p) => $p->user)->map(fn ($participant) => (object) [
                'id' => $participant->user->id,
                'name' => $participant->user->name,
            ]),
            'participants' => $thread->participants->filter(fn ($p) => $p->user)->map(fn ($participant) => (object) [
                'id' => $participant->user->id,
                'name' => $participant->user->name,
            ]),
            'latest_message' => $thread->latestMessage ? (object) [
                'body' => $thread->latestMessage->body,
                'type' => $thread->latestMessage->type,
                'attachments' => $thread->latestMessage->attachments,
                'location' => $thread->latestMessage->location,
                'preview_text' => $thread->latestMessage->preview_text,
                'created_at' => $thread->latestMessage->created_at->toIso8601String(),
            ] : null,
            'bill' => $thread->bill ? (object) [
                'address' => $thread->bill->address,
                'datetime' => Carbon::parse($thread->bill->start_time)->format('H:i').' - '.Carbon::parse($thread->bill->date)->format('d/m/Y'),
                'event_name' => $thread->bill->event ? $thread->bill->event->name : $thread->bill->custom_event,
            ] : null,
        ];
    }

    public function showThreadList(): void
    {
        $this->showThreadListOnMobile = true;
    }

    /**
     * Load more messages when user scrolls to the top
     */
    public function loadMoreMessages(): void
    {
        if (! $this->hasMoreMessages || ! $this->selectedThreadId) {
            return;
        }

        $this->messagesCurrentPage++;
        $this->loadMessages($this->selectedThreadId, true);
    }

    /**
     * Open thread and clear unread count
     */
    public function openThread(int $threadId): void
    {
        $accessibleThread = $this->findAccessibleThread($threadId);

        if (! $accessibleThread) {
            return;
        }

        $oldThreadId = $this->selectedThreadId;
        $this->selectedThreadId = $threadId;

        // clear user input message
        $this->messageBody = '';

        // reset messages pagination
        $this->messagesCurrentPage = 1;
        $this->hasMoreMessages = false;

        // get thread data
        if ($this->cachedSelectedThread && $this->cachedSelectedThread->id === $this->selectedThreadId) {
            $this->selectedThread = $this->cachedSelectedThread;
        } else {
            $this->cachedSelectedThread = null;

            $thread = collect($this->threads)->firstWhere('id', $threadId);

            if (! $thread) {
                $thread = $this->mapThread($accessibleThread->load($this->threadRelations()), Auth::id());
                $this->threads = collect($this->threads)->prepend($thread)->all();
            }

            $thread->is_unread = false;
            $this->selectedThread = $thread;
            $this->cachedSelectedThread = $thread;
        }

        if ($this->cachedMessages && $oldThreadId === $threadId) {
            $this->messages = $this->cachedMessages;
        } else {
            $this->cachedMessages = null;
            $this->loadMessages($threadId, false);
        }

        $this->showThreadListOnMobile = false;
    }

    /**
     * Load messages for the selected thread with pagination
     *
     * @param  bool  $prepend  Whether to prepend to existing messages or replace them
     */
    private function loadMessages(int $threadId, bool $prepend = false): void
    {
        $thread = $this->findAccessibleThread($threadId);

        if (! $thread) {
            return;
        }

        $thread->markAsRead(Auth::id());

        $totalMessages = $thread->messages()->count();

        // Calculate offset from the end
        $offset = max(0, $totalMessages - ($this->messagesCurrentPage * $this->messagesPerPage));

        $messages = $thread->messages()
            ->with(['user' => function ($query) {
                $query->select('id', 'name');
            }, 'media', 'call'])
            ->orderBy('created_at', 'asc')
            ->skip($offset)
            ->take($this->messagesPerPage)
            ->get();

        // Check if there are more messages to load
        $this->hasMoreMessages = $offset > 0;

        $mappedMessages = $messages->map(fn ($msg) => [
            'id' => $msg->id,
            'thread_id' => $msg->thread_id,
            'user_id' => $msg->user_id,
            'type' => $msg->type,
            'body' => $msg->body,
            'attachments' => $msg->attachments,
            'location' => $msg->location,
            'call' => $msg->call_summary,
            'preview_text' => $msg->preview_text,
            'created_at' => $msg->created_at,
            'updated_at' => $msg->updated_at,
            'user' => [
                'id' => $msg->user ? $msg->user->id : 0,
                'name' => $msg->user ? $msg->user->name : 'Người dùng đã xóa',
            ],
        ])->toArray();

        if ($prepend) {
            // Prepend older messages to the beginning
            $this->messages = array_merge($mappedMessages, $this->messages);
        } else {
            // Replace with new messages (initial load)
            $this->messages = $mappedMessages;
        }

        $this->cachedMessages = $this->messages;
    }

    /**
     * Send message to the selected thread
     */
    public function sendMessage(): void
    {
        if (empty(trim($this->messageBody)) || ! $this->canAccessSelectedThread()) {
            return;
        }

        $userId = Auth::id();
        $threadId = $this->selectedThreadId;

        try {
            $message = Message::create([
                'thread_id' => $threadId,
                'user_id' => $userId,
                'type' => Message::TYPE_TEXT,
                'body' => $this->messageBody,
            ]);
        } catch (QueryException $exception) {
            report($exception);

            return;
        }

        $this->pushAndBroadcastMessage($message);

        $this->messageBody = '';
    }

    public function sendImageMessage(): void
    {
        if ($this->pendingMessageImages === [] || ! $this->canAccessSelectedThread()) {
            return;
        }

        $this->validate([
            'messageBody' => ['nullable', 'string', 'max:5000'],
            'pendingMessageImages' => ['required', 'array', 'max:5'],
            'pendingMessageImages.*' => ['image', 'max:5120'],
        ]);

        $userId = Auth::id();
        $threadId = $this->selectedThreadId;

        try {
            $message = Message::create([
                'thread_id' => $threadId,
                'user_id' => $userId,
                'type' => Message::TYPE_IMAGE,
                'body' => filled(trim($this->messageBody)) ? trim($this->messageBody) : null,
            ]);

            foreach ($this->pendingMessageImages as $image) {
                $message
                    ->addMedia($image->getRealPath())
                    ->usingName(pathinfo($image->getClientOriginalName(), PATHINFO_FILENAME))
                    ->usingFileName($image->getClientOriginalName())
                    ->toMediaCollection(Message::MEDIA_COLLECTION_CHAT_IMAGES);
            }
        } catch (QueryException $exception) {
            report($exception);

            return;
        }

        $this->pushAndBroadcastMessage($message);
        $this->messageBody = '';
        $this->clearPendingMessageImages();
    }

    public function sendLocationMessage(float $latitude, float $longitude): void
    {
        if (! $this->canAccessSelectedThread()) {
            return;
        }

        $validator = Validator::make([
            'latitude' => $latitude,
            'longitude' => $longitude,
            'body' => $this->messageBody,
        ], [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'body' => ['nullable', 'string', 'max:5000'],
        ]);

        if ($validator->fails()) {
            return;
        }

        try {
            $message = Message::create([
                'thread_id' => $this->selectedThreadId,
                'user_id' => Auth::id(),
                'type' => Message::TYPE_LOCATION,
                'body' => filled(trim($this->messageBody)) ? trim($this->messageBody) : null,
                'location_latitude' => $latitude,
                'location_longitude' => $longitude,
                'location_label' => 'Vị trí hiện tại',
            ]);
        } catch (QueryException $exception) {
            report($exception);

            return;
        }

        $this->pushAndBroadcastMessage($message);
        $this->messageBody = '';
    }

    private function pushAndBroadcastMessage(Message $message): void
    {
        $message->load('user', 'media');

        $payload = ChatMessagePayload::forDispatch($message, Auth::user());

        $this->messages = collect($this->messages)->push($payload)->toArray();
        $this->cachedMessages = $this->messages;

        $participant = Participant::firstOrCreate([
            'thread_id' => $message->thread_id,
            'user_id' => $message->user_id,
        ]);
        $participant->last_read = now();
        $participant->save();

        SendMessage::dispatch($payload);
    }

    /**
     * Handle incoming broadcasted messages
     *
     * @param  array|null  $payload
     */
    #[On('chat:message-received')]
    public function handleBroadcastMessage($payload = null): void
    {
        if (! $payload) {
            return;
        }

        $threadId = (int) data_get($payload, 'message.thread_id');
        $senderId = (int) data_get($payload, 'sender_id');

        if ($threadId === 0 || $senderId === Auth::id()) {
            return;
        }

        $messageData = data_get($payload, 'message');
        $userData = data_get($payload, 'user');

        if (! is_array($messageData) || ! is_array($userData)) {
            return;
        }

        // Add new message to the list if viewing this thread
        if ($threadId === $this->selectedThreadId) {
            $newMessage = [
                'id' => $messageData['id'],
                'thread_id' => $messageData['thread_id'],
                'user_id' => $messageData['user_id'],
                'type' => $messageData['type'] ?? Message::TYPE_TEXT,
                'body' => $messageData['body'] ?? null,
                'attachments' => $messageData['attachments'] ?? [],
                'location' => $messageData['location'] ?? null,
                'call' => $messageData['call'] ?? null,
                'preview_text' => $messageData['preview_text'] ?? (string) ($messageData['body'] ?? ''),
                'created_at' => Carbon::parse($messageData['created_at']),
                'updated_at' => Carbon::parse($messageData['updated_at']),
                'user' => [
                    'id' => $userData['id'],
                    'name' => $userData['name'],
                ],
            ];

            $this->messages = collect($this->messages)->push($newMessage)->toArray();
            $this->cachedMessages = $this->messages;

            Thread::withTrashed()->find($threadId)?->markAsRead(Auth::id());
        }

        $this->updateThreadInList($threadId, $messageData);
    }

    /**
     * Update thread in the list with the latest message
     */
    private function updateThreadInList(int $threadId, array $messageData): void
    {
        $threads = collect($this->threads);

        if ($threads->isEmpty()) {
            return;
        }

        $index = $threads->search(fn ($thread) => $thread->id === $threadId);

        if ($index === false) {
            return;
        }

        $thread = clone $threads[$index];

        $createdAt = Carbon::parse($messageData['created_at']);

        $thread->latest_message = (object) [
            'body' => $messageData['body'] ?? null,
            'type' => $messageData['type'] ?? Message::TYPE_TEXT,
            'attachments' => $messageData['attachments'] ?? [],
            'location' => $messageData['location'] ?? null,
            'preview_text' => $messageData['preview_text'] ?? (string) ($messageData['body'] ?? ''),
            'created_at' => $createdAt->toIso8601String(),
        ];
        $thread->updated_at = $createdAt;

        // Mark as unread if not currently viewing this thread
        if ($threadId !== $this->selectedThreadId) {
            $thread->is_unread = true;
        }

        $threads->forget($index);
        $threads->prepend($thread);

        $this->threads = $threads->values()->all();
    }

    /**
     * Soft delete the chat
     */
    public function deleteChat()
    {
        if ($this->selectedThreadId == null) {
            return;
        }

        $thread = Thread::find($this->selectedThreadId);
        if ($thread) {
            $thread->delete();

            Notification::make()
                ->title('Đã xóa đoạn chat')
                ->success()
                ->send();

            $this->selectedThreadId = null;
            $this->selectedThread = null;
            $this->messages = [];
            $this->loadThreads();
        }
    }

    /**
     * Restore the soft deleted chat
     */
    public function restoreChat()
    {
        if ($this->selectedThreadId == null) {
            return;
        }

        $thread = Thread::withTrashed()->find($this->selectedThreadId);
        if ($thread && $thread->trashed()) {
            $thread->restore();

            Notification::make()
                ->title('Đã khôi phục đoạn chat')
                ->success()
                ->send();

            $this->selectedThreadId = null;
            $this->selectedThread = null;
            $this->messages = [];
            $this->loadThreads();
        }
    }
}
