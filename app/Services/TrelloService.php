<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TrelloService
{
    private const BASE_URL = 'https://api.trello.com/1';

    private string $apiKey;

    public function __construct()
    {
        $this->apiKey = config('services.trello.key') ?? '';
    }

    private function ensureApiKey(): void
    {
        if ($this->apiKey === '') {
            throw new \RuntimeException('Trello API-sleutel niet geconfigureerd.');
        }
    }

    /**
     * @return list<array{id: string, name: string, url: string}>
     */
    public function getBoards(string $token): array
    {
        $this->ensureApiKey();

        $response = Http::get(self::BASE_URL.'/members/me/boards', [
            'key' => $this->apiKey,
            'token' => $token,
            'fields' => 'name,url',
            'filter' => 'open',
        ]);

        if (! $response->successful()) {
            Log::warning('Trello boards ophalen mislukt: '.$response->body());

            throw new \RuntimeException('Trello boards konden niet worden opgehaald.');
        }

        return $response->json();
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function getLists(string $token, string $boardId): array
    {
        $this->ensureApiKey();

        $response = Http::get(self::BASE_URL."/boards/{$boardId}/lists", [
            'key' => $this->apiKey,
            'token' => $token,
            'fields' => 'name',
            'filter' => 'open',
        ]);

        if (! $response->successful()) {
            Log::warning("Trello lijsten ophalen mislukt voor board {$boardId}: ".$response->body());

            throw new \RuntimeException('Trello lijsten konden niet worden opgehaald.');
        }

        return $response->json();
    }

    /**
     * @return array{id: string, url: string}
     */
    public function createCard(string $token, string $listId, string $name, string $desc = ''): array
    {
        $this->ensureApiKey();

        $response = Http::post(self::BASE_URL.'/cards', [
            'key' => $this->apiKey,
            'token' => $token,
            'idList' => $listId,
            'name' => mb_substr($name, 0, 500),
            'desc' => mb_substr($desc, 0, 16000),
        ]);

        if (! $response->successful()) {
            Log::warning("Trello kaart aanmaken mislukt voor lijst {$listId}: ".$response->body());

            throw new \RuntimeException('Trello kaart kon niet worden aangemaakt.');
        }

        return [
            'id' => $response->json('id'),
            'url' => $response->json('url'),
        ];
    }
}
