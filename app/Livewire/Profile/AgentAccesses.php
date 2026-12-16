<?php

namespace App\Livewire\Profile;

use App\Actions\Mcp\CreateMcpAccess;
use App\Actions\Mcp\RevokeMcpAccess;
use App\Actions\Mcp\UpdateMcpAccess;
use App\Models\ChatConversation;
use App\Models\ChatProvider;
use App\Models\McpAccess;
use App\Models\Module;
use App\Models\User;
use App\Services\Chats\ChatProviderRegistry;
use App\Support\Mcp\McpClientGuide;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The profile's "AI agents" tab: the MCP server's address, the accesses the
 * user gave AI agents (McpAccess) with what each reaches and when it was
 * last used, a sheet to create or change one (a name, the chat channels,
 * every conversation or only some, picked by search) and how to plug the
 * server into the main AI clients (McpClientGuide). A new access's token
 * is shown once, inside those instructions; revoking one cuts the agent
 * off at its next call.
 *
 * @property-read Collection<int, McpAccess> $accesses
 * @property-read \Illuminate\Support\Collection<int, ChatProvider> $availableProviders
 * @property-read Collection<int, ChatConversation> $conversationOptions
 * @property-read Collection<int, ChatConversation> $pickedConversations
 */
class AgentAccesses extends Component
{
    public const int OPTIONS_SHOWN = 20;

    public bool $showForm = false;

    #[Locked]
    public ?string $editingId = null;

    public string $accessName = '';

    /** @var list<string> */
    public array $providers = [];

    public bool $allConversations = false;

    /** @var list<string> */
    public array $conversations = [];

    public string $conversationSearch = '';

    /**
     * The new access's token, shown once with the instructions.
     */
    #[Locked]
    public ?string $issuedToken = null;

    #[Locked]
    public ?string $issuedName = null;

    public function mount(?string $conversation = null): void
    {
        // Opened from a conversation ("let an agent message them"): a new access to it alone.
        if ($conversation !== null) {
            $found = ChatConversation::query()->ofUser($this->user())->byFriendlyId($conversation)->with('provider')->first();

            if ($found !== null) {
                $this->create();
                $this->accessName = mb_substr($found->displayName(), 0, McpAccess::MAX_NAME_LENGTH);
                $this->providers = [$found->provider->slug];
                $this->conversations = [$found->friendly_id];
            }
        }
    }

    /**
     * @return Collection<int, McpAccess>
     */
    #[Computed]
    public function accesses(): Collection
    {
        return $this->user()->mcpAccesses()
            ->with(['providers', 'conversations', 'token'])
            ->latest()
            ->get();
    }

    /**
     * @return \Illuminate\Support\Collection<int, ChatProvider>
     */
    #[Computed]
    public function availableProviders(): \Illuminate\Support\Collection
    {
        return app(ChatProviderRegistry::class)->providersFor($this->user());
    }

    /**
     * The conversations of the channels picked that match the search, not
     * picked yet.
     *
     * @return Collection<int, ChatConversation>
     */
    #[Computed]
    public function conversationOptions(): Collection
    {
        $search = mb_trim($this->conversationSearch);

        return ChatConversation::query()
            ->ofUser($this->user())
            ->whereIn('chat_provider_id', $this->availableProviders->whereIn('slug', $this->providers)->map(fn (ChatProvider $provider): int => $provider->id)->all())
            ->whereNotIn('friendly_id', $this->conversations)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('name', "%{$search}%")
                ->orWhereLike('nickname', "%{$search}%")))
            ->with('provider')
            ->recentFirst()
            ->limit(self::OPTIONS_SHOWN)
            ->get();
    }

    /**
     * @return Collection<int, ChatConversation>
     */
    #[Computed]
    public function pickedConversations(): Collection
    {
        return ChatConversation::query()
            ->ofUser($this->user())
            ->whereIn('friendly_id', $this->conversations)
            ->with('provider')
            ->get();
    }

    /**
     * How to plug the server in, with the new token when there is one.
     */
    public function guide(): McpClientGuide
    {
        return new McpClientGuide(url('/mcp'), $this->issuedToken);
    }

    public function canCreate(): bool
    {
        return $this->user()->can('access-module', Module::CHATS) && $this->availableProviders->isNotEmpty();
    }

    public function create(): void
    {
        $this->resetErrorBag();
        $this->reset('editingId', 'accessName', 'allConversations', 'conversations', 'conversationSearch');
        $first = $this->availableProviders->first();
        $this->providers = $first === null ? [] : [$first->slug];
        $this->showForm = true;
    }

    public function edit(string $accessId): void
    {
        $access = $this->accessOf($accessId);

        $this->resetErrorBag();
        $this->reset('conversationSearch');
        $this->editingId = $access->friendly_id;
        $this->accessName = $access->name;
        $this->providers = array_values($access->providers->pluck('slug')->all());
        $this->allConversations = $access->all_conversations;
        $this->conversations = array_values($access->conversations->pluck('friendly_id')->all());
        $this->showForm = true;
    }

    public function pick(string $conversationId): void
    {
        if (! in_array($conversationId, $this->conversations, true)) {
            $this->conversations[] = $conversationId;
        }

        unset($this->conversationOptions, $this->pickedConversations);
    }

    public function unpick(string $conversationId): void
    {
        $this->conversations = array_values(array_diff($this->conversations, [$conversationId]));
        unset($this->conversationOptions, $this->pickedConversations);
    }

    public function updatedProviders(): void
    {
        unset($this->conversationOptions);
    }

    public function save(CreateMcpAccess $createAccess, UpdateMcpAccess $updateAccess): void
    {
        $this->resetErrorBag();

        try {
            $this->persist($createAccess, $updateAccess);
        } catch (ValidationException $exception) {
            // The Action names the field `name`; here it is `accessName`.
            $errors = $exception->errors();

            if (isset($errors['name'])) {
                $errors['accessName'] = $errors['name'];
                unset($errors['name']);
            }

            throw ValidationException::withMessages($errors);
        }

        $this->showForm = false;
        unset($this->accesses);
    }

    private function persist(CreateMcpAccess $createAccess, UpdateMcpAccess $updateAccess): void
    {

        $input = [
            'name' => $this->accessName,
            'providers' => $this->providers,
            'all_conversations' => $this->allConversations,
            'conversations' => $this->conversations,
        ];

        if ($this->editingId === null) {
            $issued = $createAccess($this->user(), $input);
            $this->issuedToken = $issued->plainTextToken;
            $this->issuedName = $issued->access->name;
        } else {
            $updateAccess($this->user(), $this->accessOf($this->editingId), $input);
        }
    }

    public function forgetToken(): void
    {
        $this->reset('issuedToken', 'issuedName');
    }

    public function revoke(string $accessId, RevokeMcpAccess $revokeAccess): void
    {
        $revokeAccess($this->user(), $this->accessOf($accessId));
        unset($this->accesses);
    }

    public function render(): View
    {
        return view('livewire.profile.agent-accesses');
    }

    private function accessOf(string $accessId): McpAccess
    {
        return $this->user()->mcpAccesses()->byFriendlyId($accessId)->with(['providers', 'conversations'])->firstOrFail();
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
