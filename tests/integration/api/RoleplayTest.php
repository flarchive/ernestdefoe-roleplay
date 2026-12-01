<?php

namespace ErnestDefoe\Roleplay\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class RoleplayTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'ernestdefoe-roleplay');

        $posts = [];
        for ($n = 1; $n <= 8; $n++) {
            $posts[] = ['id' => $n, 'discussion_id' => 1, 'number' => $n, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Post '.$n.'</p></t>'];
        }
        $posts[] = ['id' => 20, 'discussion_id' => 2, 'number' => 1, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Secret</p></t>', 'is_private' => 1];
        $posts[] = ['id' => 30, 'discussion_id' => 3, 'number' => 1, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Chat</p></t>'];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'player', 'email' => 'player@machine.local', 'is_email_confirmed' => 1],
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'Role-play', 'slug' => 'rp', 'position' => 0],
                ['id' => 2, 'name' => 'General', 'slug' => 'general', 'position' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'The tavern', 'created_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 8],
                ['id' => 2, 'title' => 'Private', 'created_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 20, 'comment_count' => 1, 'is_private' => 1],
                ['id' => 3, 'title' => 'Off topic', 'created_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 30, 'comment_count' => 1],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
                ['discussion_id' => 3, 'tag_id' => 2],
            ],
            Post::class => $posts,
            'rp_characters' => [
                ['id' => 1, 'user_id' => 2, 'name' => 'Aria', 'slug' => 'aria', 'status' => 'approved'],
                ['id' => 2, 'user_id' => 3, 'name' => 'Bram', 'slug' => 'bram', 'status' => 'approved'],
                ['id' => 3, 'user_id' => 2, 'name' => 'Old', 'slug' => 'old', 'status' => 'archived'],
            ],
            'rp_cards' => [
                ['id' => 1, 'user_id' => 2, 'name' => 'Slash', 'attack_expr' => '1d20+50', 'damage_expr' => '1d4', 'is_public' => 0],
                ['id' => 2, 'user_id' => 3, 'name' => 'Secret move', 'is_public' => 0],
                ['id' => 3, 'user_id' => 3, 'name' => 'Shared bolt', 'is_public' => 1],
            ],
        ]);
    }

    private function call(string $method, string $path, ?int $actor, array $body = [], array $query = []): ResponseInterface
    {
        $request = $this->request($method, $path, array_filter(['authenticatedAs' => $actor, 'json' => $body ?: null]))->withQueryParams($query);

        // A guest has no session to carry a CSRF token, and the post tests
        // reply several times a second; neither check is what is tested here.
        return $this->send($request->withAttribute('bypassCsrfToken', true)->withAttribute('bypassThrottling', true));
    }

    private function data(ResponseInterface $response): mixed
    {
        return json_decode((string) $response->getBody(), true)['data'] ?? null;
    }

    #[Test]
    public function a_member_sees_and_changes_only_their_own_characters()
    {
        $this->assertSame(401, $this->call('GET', '/api/rp/characters', null)->getStatusCode());

        $this->assertSame(['Aria'], array_column($this->data($this->call('GET', '/api/rp/characters', 2)), 'name'), 'Not Bram, and not the archived one');

        $this->assertSame(404, $this->call('PATCH', '/api/rp/characters/2', 2, ['name' => 'Stolen'])->getStatusCode());
        $this->assertSame(404, $this->call('DELETE', '/api/rp/characters/2', 2)->getStatusCode());
        $this->assertSame('Bram', $this->database()->table('rp_characters')->where('id', 2)->value('name'));

        $created = $this->data($this->call('POST', '/api/rp/characters', 2, ['name' => 'Aria', 'color' => 'red', 'avatarUrl' => 'javascript:alert(1)']));
        $this->assertSame('aria-2', $created['slug'], 'A unique slug');
        $this->assertNull($created['color']);
        $this->assertNull($created['avatarUrl'], 'Only an http(s) avatar');

        $this->assertSame(204, $this->call('DELETE', '/api/rp/characters/1', 2)->getStatusCode());
        $this->assertSame('archived', $this->database()->table('rp_characters')->where('id', 1)->value('status'), 'Archived, so old posts keep their speaker');
    }

    #[Test]
    public function the_deck_is_your_own_cards_and_the_public_ones()
    {
        $this->assertSame(['Shared bolt', 'Slash'], array_column($this->data($this->call('GET', '/api/rp/cards', 2)), 'name'));

        $this->assertSame(404, $this->call('PATCH', '/api/rp/cards/3', 2, ['name' => 'Mine now'])->getStatusCode(), 'Public is not shared ownership');
        $this->assertSame(404, $this->call('DELETE', '/api/rp/cards/2', 2)->getStatusCode());
        $this->assertSame(422, $this->call('POST', '/api/rp/cards', 2, ['name' => 'Bad', 'damageExpr' => '1d6; drop table'])->getStatusCode());
        $this->assertSame(3, $this->database()->table('rp_cards')->count());
    }

    #[Test]
    public function an_encounter_lives_only_where_its_discussion_can_be_seen()
    {
        $this->assertSame(404, $this->call('GET', '/api/rp/encounters', 2, [], ['discussionId' => 2])->getStatusCode(), 'Core hides private discussions from everyone here');
        $this->assertSame(404, $this->call('POST', '/api/rp/encounters', 2, ['discussionId' => 2])->getStatusCode());

        $this->database()->table('rp_encounters')->insert(['id' => 9, 'discussion_id' => 2, 'gm_user_id' => 2, 'status' => 'setup']);
        $this->assertSame(404, $this->call('POST', '/api/rp/encounters/9/join', 2, ['characterId' => 1])->getStatusCode());
        $this->assertSame(404, $this->call('POST', '/api/rp/encounters/9/combatants', 2, ['name' => 'Goblin'])->getStatusCode(), 'Even its own GM, once the discussion is out of reach');
    }

    #[Test]
    public function encounters_run_only_in_role_play_tags()
    {
        $this->setting('ernestdefoe-roleplay.tags', 'rp');

        $this->assertSame(403, $this->call('POST', '/api/rp/encounters', 2, ['discussionId' => 3])->getStatusCode());

        $response = $this->call('POST', '/api/rp/encounters', 2, ['discussionId' => 1, 'name' => 'Ambush']);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue($this->data($response)['isGm']);
    }

    #[Test]
    public function players_join_encounters_only_in_role_play_tags()
    {
        $this->setting('ernestdefoe-roleplay.tags', 'rp');
        $this->database()->table('rp_encounters')->insert([
            ['id' => 7, 'discussion_id' => 1, 'gm_user_id' => 2, 'status' => 'setup'],
            ['id' => 8, 'discussion_id' => 3, 'gm_user_id' => 2, 'status' => 'setup'],
        ]);

        $outside = $this->call('POST', '/api/rp/encounters/8/join', 3, ['characterId' => 2]);
        $this->assertSame(422, $outside->getStatusCode());
        $this->assertSame($this->trans('not_rp_discussion'), json_decode((string) $outside->getBody(), true)['errors'][0]['detail'], 'The translated reason');
        $this->assertSame(0, $this->database()->table('rp_combatants')->where('encounter_id', 8)->count());

        $inside = $this->call('POST', '/api/rp/encounters/7/join', 3, ['characterId' => 2]);
        $this->assertSame(200, $inside->getStatusCode(), (string) $inside->getBody());
        $this->assertSame('Bram', $this->data($inside)['name']);
    }

    #[Test]
    public function posts_are_written_in_character_only_in_role_play_tags()
    {
        $this->setting('ernestdefoe-roleplay.tags', 'rp');
        $reply = fn (int $discussion, ?int $character) => $this->call('POST', '/api/posts', 2, ['data' => ['type' => 'posts', 'attributes' => array_filter(['content' => 'Hello', 'characterId' => $character]), 'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => (string) $discussion]]]]]);

        $outside = $reply(3, 1);
        $this->assertSame(422, $outside->getStatusCode());
        $this->assertSame($this->trans('not_rp_discussion'), json_decode((string) $outside->getBody(), true)['errors'][0]['detail'], 'The translated reason');
        $this->assertSame(0, $this->database()->table('rp_post_character')->count());
        $this->assertSame(0, (int) $this->database()->table('rp_characters')->where('id', 1)->value('post_count'));

        $this->assertSame(201, $reply(3, null)->getStatusCode(), 'An ordinary reply there is untouched');

        $inside = $reply(1, 1);
        $this->assertSame(201, $inside->getStatusCode(), (string) $inside->getBody());
        $this->assertSame('Aria', $this->data($inside)['attributes']['rpCharacter']['name'] ?? null);
    }

    #[Test]
    public function what_the_api_creates_is_timestamped()
    {
        $encounter = $this->data($this->call('POST', '/api/rp/encounters', 2, ['discussionId' => 1]))['id'];
        $character = $this->data($this->call('POST', '/api/rp/characters', 2, ['name' => 'Cass']))['id'];
        $card = $this->data($this->call('POST', '/api/rp/cards', 2, ['name' => 'Feint']))['id'];
        $combatant = $this->data($this->call('POST', "/api/rp/encounters/$encounter/combatants", 2, ['name' => 'Goblin']))['id'];

        foreach (['rp_encounters' => $encounter, 'rp_characters' => $character, 'rp_cards' => $card, 'rp_combatants' => $combatant] as $table => $id) {
            $row = $this->database()->table($table)->where('id', $id)->first();
            $this->assertNotNull($row->created_at, "$table.created_at");
            $this->assertNotNull($row->updated_at, "$table.updated_at");
        }
    }

    #[Test]
    public function only_the_gm_runs_an_encounter_and_players_join_as_their_own_characters()
    {
        $id = $this->data($this->call('POST', '/api/rp/encounters', 2, ['discussionId' => 1]))['id'];

        $this->assertSame(403, $this->call('POST', "/api/rp/encounters/$id/combatants", 3, ['name' => 'Dragon'])->getStatusCode());
        $this->assertSame(403, $this->call('POST', "/api/rp/encounters/$id/start", 3)->getStatusCode());

        $this->assertSame(404, $this->call('POST', "/api/rp/encounters/$id/join", 3, ['characterId' => 1])->getStatusCode(), 'Someone else\'s character');
        $joined = $this->data($this->call('POST', "/api/rp/encounters/$id/join", 3, ['characterId' => 2]));
        $this->assertSame('Bram', $joined['name']);
        $again = $this->data($this->call('POST', "/api/rp/encounters/$id/join", 3, ['characterId' => 2]));
        $this->assertSame($joined['id'], $again['id'], 'Joining twice is one combatant');

        $goblin = $this->data($this->call('POST', "/api/rp/encounters/$id/combatants", 2, ['name' => 'Goblin', 'team' => 'foe', 'maxHp' => 3]));
        $this->assertSame(403, $this->call('DELETE', '/api/rp/combatants/'.$goblin['id'], 3)->getStatusCode());

        $this->assertSame(200, $this->call('POST', "/api/rp/encounters/$id/start", 2)->getStatusCode());
        $this->assertSame(422, $this->call('POST', "/api/rp/encounters/$id/join", 3, ['characterId' => 2])->getStatusCode(), 'Too late once it has started');
    }

    #[Test]
    public function a_card_is_played_by_the_gm_or_by_the_owner_on_their_turn()
    {
        $id = $this->data($this->call('POST', '/api/rp/encounters', 2, ['discussionId' => 1]))['id'];
        $bram = $this->data($this->call('POST', "/api/rp/encounters/$id/join", 3, ['characterId' => 2]))['id'];
        $goblin = $this->data($this->call('POST', "/api/rp/encounters/$id/combatants", 2, ['name' => 'Goblin', 'team' => 'foe', 'maxHp' => 3]))['id'];
        $this->call('POST', "/api/rp/encounters/$id/start", 2);

        // Make it the goblin's turn: Bram's owner may not act now.
        $this->database()->table('rp_encounters')->where('id', $id)->update(['order' => json_encode([$goblin, $bram]), 'turn_index' => 0]);
        $this->assertSame(403, $this->call('POST', "/api/rp/encounters/$id/play", 3, ['actorCombatantId' => $bram, 'cardId' => 3, 'targetCombatantId' => $goblin])->getStatusCode());

        $this->database()->table('rp_encounters')->where('id', $id)->update(['turn_index' => 1]);
        $this->assertSame(404, $this->call('POST', "/api/rp/encounters/$id/play", 3, ['actorCombatantId' => $bram, 'cardId' => 1])->getStatusCode(), 'Not a card Bram\'s owner may use');
        $this->assertSame(200, $this->call('POST', "/api/rp/encounters/$id/play", 3, ['actorCombatantId' => $bram, 'cardId' => 3, 'targetCombatantId' => $goblin])->getStatusCode());

        // The GM can act for anyone, any time.
        $played = $this->data($this->call('POST', "/api/rp/encounters/$id/play", 2, ['actorCombatantId' => $goblin, 'cardId' => 1, 'targetCombatantId' => $bram]));
        $this->assertTrue($played['result']['hit'] ?? false, '1d20+50 always hits');
    }

    #[Test]
    public function damage_below_zero_never_heals_and_hp_never_passes_max()
    {
        $this->database()->table('rp_cards')->insert(['id' => 4, 'user_id' => 2, 'name' => 'Feeble poke', 'attack_expr' => '1d20+50', 'damage_expr' => '1d4-10', 'is_public' => 0]);
        $id = $this->data($this->call('POST', '/api/rp/encounters', 2, ['discussionId' => 1]))['id'];
        $aria = $this->data($this->call('POST', "/api/rp/encounters/$id/combatants", 2, ['name' => 'Aria']))['id'];
        $goblin = $this->data($this->call('POST', "/api/rp/encounters/$id/combatants", 2, ['name' => 'Goblin', 'team' => 'foe', 'maxHp' => 10]))['id'];
        $this->call('POST', "/api/rp/encounters/$id/start", 2);
        $this->database()->table('rp_combatants')->where('id', $goblin)->update(['hp' => 6]);

        $play = fn () => $this->data($this->call('POST', "/api/rp/encounters/$id/play", 2, ['actorCombatantId' => $aria, 'cardId' => 4, 'targetCombatantId' => $goblin]))['result'];

        // 1d4-10 always totals below zero.
        $result = $play();
        $this->assertTrue($result['hit']);
        $this->assertLessThan(0, $result['damage']['total']);
        $this->assertSame(0, $result['amount'], 'Counts as 0 damage');
        $this->assertSame(6, $result['targetHp'], 'Not healed');
        $this->assertSame(6, (int) $this->database()->table('rp_combatants')->where('id', $goblin)->value('hp'));

        // HP somehow above max (e.g. the GM lowered it) is pulled back to max, not kept.
        $this->database()->table('rp_combatants')->where('id', $goblin)->update(['hp' => 15]);
        $this->assertSame(10, $play()['targetHp']);
        $this->assertSame(10, (int) $this->database()->table('rp_combatants')->where('id', $goblin)->value('hp'));
    }

    #[Test]
    public function a_fighter_removed_mid_fight_leaves_the_turn_order()
    {
        $id = $this->data($this->call('POST', '/api/rp/encounters', 2, ['discussionId' => 1]))['id'];
        foreach (['A', 'B', 'C'] as $name) {
            $this->call('POST', "/api/rp/encounters/$id/combatants", 2, ['name' => $name]);
        }
        $enc = $this->data($this->call('POST', "/api/rp/encounters/$id/start", 2));
        [$first, $second, $third] = $enc['order'];

        // Remove the fighter whose turn it is: the turn passes to the next one in line.
        $this->assertSame(204, $this->call('DELETE', "/api/rp/combatants/$first", 2)->getStatusCode());
        $enc = $this->data($this->call('GET', '/api/rp/encounters', 2, [], ['discussionId' => 1]));
        $this->assertSame([$second, $third], $enc['order']);
        $this->assertSame($second, $enc['activeId']);

        // Removing the last of a round on their turn starts the next round.
        $this->call('POST', "/api/rp/encounters/$id/next", 2);
        $this->call('DELETE', "/api/rp/combatants/$third", 2);
        $enc = $this->data($this->call('GET', '/api/rp/encounters', 2, [], ['discussionId' => 1]));
        $this->assertSame([$second], $enc['order']);
        $this->assertSame($second, $enc['activeId']);
        $this->assertSame(2, $enc['round']);

        // Removing one earlier in the order keeps the turn on the same fighter.
        $fourth = $this->data($this->call('POST', "/api/rp/encounters/$id/combatants", 2, ['name' => 'D']))['id'];
        $this->database()->table('rp_encounters')->where('id', $id)->update(['order' => json_encode([$fourth, $second]), 'turn_index' => 1]);
        $this->call('DELETE', "/api/rp/combatants/$fourth", 2);
        $enc = $this->data($this->call('GET', '/api/rp/encounters', 2, [], ['discussionId' => 1]));
        $this->assertSame([$second], $enc['order']);
        $this->assertSame($second, $enc['activeId']);
        $this->assertSame(2, $enc['round']);
    }

    #[Test]
    public function the_next_turn_skips_the_fallen_and_waits_when_nobody_stands()
    {
        $id = $this->data($this->call('POST', '/api/rp/encounters', 2, ['discussionId' => 1]))['id'];
        foreach (['A', 'B', 'C'] as $name) {
            $this->call('POST', "/api/rp/encounters/$id/combatants", 2, ['name' => $name]);
        }
        [$first, $second, $third] = $this->data($this->call('POST', "/api/rp/encounters/$id/start", 2))['order'];

        $this->database()->table('rp_combatants')->where('id', $second)->update(['is_down' => true]);
        $enc = $this->data($this->call('POST', "/api/rp/encounters/$id/next", 2));
        $this->assertSame($third, $enc['activeId'], 'The fallen fighter is skipped');
        $this->assertSame(1, $enc['round']);

        $this->database()->table('rp_combatants')->whereIn('id', [$first, $third])->update(['is_down' => true]);
        $enc = $this->data($this->call('POST', "/api/rp/encounters/$id/next", 2));
        $this->assertSame($third, $enc['activeId'], 'Nobody left to act: the turn stays put');
        $this->assertSame(1, $enc['round'], 'and no empty rounds pile up');
    }

    #[Test]
    public function a_post_is_written_as_your_own_character_only()
    {
        $reply = fn (int $character) => $this->call('POST', '/api/posts', 2, ['data' => ['type' => 'posts', 'attributes' => ['content' => 'In character', 'characterId' => $character], 'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]]]]);

        $mine = $reply(1);
        $this->assertSame(201, $mine->getStatusCode(), (string) $mine->getBody());
        $this->assertSame('Aria', $this->data($mine)['attributes']['rpCharacter']['name'] ?? null);
        $this->assertSame(1, (int) $this->database()->table('rp_characters')->where('id', 1)->value('post_count'));

        $this->assertNull($this->data($reply(2))['attributes']['rpCharacter'], 'Someone else\'s character');
        $this->assertNull($this->data($reply(3))['attributes']['rpCharacter'], 'An archived character');
    }

    #[Test]
    public function the_speakers_of_a_page_of_posts_load_in_one_query()
    {
        $this->app();
        $links = [];
        for ($post = 1; $post <= 8; $post++) {
            $links[] = ['post_id' => $post, 'character_id' => 1 + $post % 2];
        }
        $this->database()->table('rp_post_character')->insert($links);

        // The repeated-query detector fails the request on an N+1.
        $response = $this->call('GET', '/api/posts', 2, [], ['filter' => ['discussion' => 1]]);
        $this->assertSame(200, $response->getStatusCode());
        $names = array_map(fn ($p) => $p['attributes']['rpCharacter']['name'] ?? null, $this->data($response));
        $this->assertSame(['Bram', 'Aria', 'Bram', 'Aria', 'Bram', 'Aria', 'Bram', 'Aria'], $names);
    }

    /** A message as the forum renders it: the raw key on Flarum 2.0 (no strings loaded in tests), the English sentence on 2.x (default-language fallback). */
    private function trans(string $key, array $params = []): string
    {
        return $this->app()->getContainer()->make('translator')->trans('ernestdefoe-roleplay.api.'.$key, $params);
    }
}
