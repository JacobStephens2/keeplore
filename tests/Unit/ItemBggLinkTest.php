<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ItemBggLinkTest extends TestCase
{
    private function source(string $path): string
    {
        return (string) file_get_contents(PROJECT_PATH . $path);
    }

    // The Item form's BGG fields on each page: tests/Integration/ItemFormTest.php.

    public function test_the_lookup_button_does_not_carry_a_second_keep_marker(): void
    {
        $this->assertStringNotContainsString('data-keep-title', $this->source('/private/shared/bgg_lookup_panel.php'));
        $this->assertStringNotContainsString('keepTitle', $this->source('/ui/artifacts/new-bgg.js'));
        $this->assertStringNotContainsString('itemPicturePreview', $this->source('/ui/artifacts/new-bgg.js'));
    }

    public function test_show_page_links_to_the_item(): void
    {
        $this->assertStringContainsString("item_bgg_link_html(\$object['bgg_url']", $this->source('/ui/artifacts/show.php'));
    }

    public function test_create_loads_the_bgg_lookup_panel_script(): void
    {
        $panel = $this->source('/private/shared/bgg_lookup_panel.php');
        foreach (['requestBggData', 'bggLookupStatus', 'bggConfirm', 'bggUseMatch', 'bggOtherMatches'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $panel, $id);
        }
        $this->assertStringContainsString("url_for('/artifacts/new-bgg.js')", $this->source('/ui/artifacts/new.php'));
    }

    public function test_stored_link_is_null_when_blank(): void
    {
        $this->assertNull(item_bgg_fields_for_storage(['bgg_url' => ''])['bgg_url']);
        $this->assertNull(item_bgg_fields_for_storage(['bgg_url' => 'javascript:alert(1)'])['bgg_url']);
        $this->assertSame('https://boardgamegeek.com/boardgame/171', item_bgg_fields_for_storage(['bgg_url' => 'http://boardgamegeek.com/boardgame/171'])['bgg_url']);
    }

    public function test_show_page_states_the_bgg_vote_basis(): void
    {
        $this->assertStringContainsString('item_bgg_basis_html($object)', $this->source('/ui/artifacts/show.php'));
    }

    public function test_bgg_lookup_returns_the_field_bases(): void
    {
        $this->assertStringContainsString("item_bgg_field_bases(\$result['fields'])", $this->source('/ui/artifacts/bgg-data.php'));
        $this->assertStringContainsString('showBases(pending.basis)', $this->source('/ui/artifacts/new-bgg.js'));
    }

    public function test_bgg_storage_drops_the_vote_basis_without_a_link(): void
    {
        $this->assertSame(
            ['bgg_url' => 'https://boardgamegeek.com/boardgame/621', 'bgg_player_votes' => 19, 'bgg_age_basis' => 'community', 'BGG_Rat' => '7.09'],
            item_bgg_fields_for_storage(['bgg_url' => 'https://boardgamegeek.com/boardgame/621', 'bgg_player_votes' => '19', 'bgg_age_basis' => 'community', 'BGG_Rat' => '7.09024'])
        );
        $this->assertSame(
            ['bgg_url' => null, 'bgg_player_votes' => null, 'bgg_age_basis' => null, 'BGG_Rat' => null],
            item_bgg_fields_for_storage(['bgg_url' => '', 'bgg_player_votes' => '19', 'bgg_age_basis' => 'community', 'BGG_Rat' => '7.09'])
        );
        $this->assertSame(
            ['bgg_url' => 'https://boardgamegeek.com/boardgame/621', 'bgg_player_votes' => null, 'bgg_age_basis' => null, 'BGG_Rat' => null],
            item_bgg_fields_for_storage(['bgg_url' => 'https://boardgamegeek.com/boardgame/621', 'bgg_player_votes' => 'many', 'bgg_age_basis' => 'guess', 'BGG_Rat' => 'nope'])
        );
    }
}
