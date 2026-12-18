<?php

require_once __DIR__ . '/BggRatings.php';
require_once __DIR__ . '/Items.php';
require_once __DIR__ . '/Preferences.php';
require_once __DIR__ . '/ProposalOutcomes.php';
require_once __DIR__ . '/Types.php';
require_once __DIR__ . '/Uses.php';
require_once dirname(__DIR__) . '/item_facts.php';
require_once dirname(__DIR__) . '/item_form.php';
require_once dirname(__DIR__) . '/item_types.php';

/** Reads or saves one Item for the authenticated owner. */
final class EditItemPage
{
    public function __construct(private mysqli $db, private int $ownerId)
    {
    }

    /**
     * Pass a validated Item ID and, on a save, the submitted form fields.
     * Null reads the page. An empty array still submits a save.
     * Unavailable has no page data. Saved includes the ID for redirecting.
     * Render includes the draft form, any validation errors and all panels.
     */
    public function readOrSave(int $id, ?array $submission = null): array
    {
        $items = new Items($this->db, $this->ownerId);
        $item = $items->find($id);
        if ($item === null) {
            return ['status' => 'unavailable'];
        }

        $defaultInterval = (new Preferences($this->db, $this->ownerId))->get()['default_use_interval'];
        $draft = $item;
        $errors = [];
        if ($submission !== null) {
            $input = item_form_input($submission);
            try {
                $items->update($id, $input);
                return ['status' => 'saved', 'item_id' => $id];
            } catch (ItemInvalid $invalid) {
                $errors = $invalid->errors;
                $draft = item_form_draft($item, $input);
            } catch (OutOfBoundsException) {
                return ['status' => 'unavailable'];
            }
        }

        $bggUrl = normalize_item_bgg_url($draft['bgg_url'] ?? '');
        $bgg = new BggRatings($this->db, $this->ownerId);
        $ratings = $bgg->forItems([$id])[$id] ?? [];
        $ratingEditors = [];
        foreach ($bgg->reviewers() as $reviewer) {
            $rating = $ratings[$reviewer]['rating'] ?? null;
            $ratingEditors[] = [
                'reviewer' => $reviewer,
                'rating' => $rating === null ? '' : bgg_score_text($rating),
                'comment' => $ratings[$reviewer]['comment'] ?? '',
            ];
        }

        $types = (new Types($this->db, $this->ownerId))->all();
        $uses = (new Uses($this->db, $this->ownerId))->all(['item_id' => $id]);
        $proposalHistory = (new ProposalOutcomes($this->db, $this->ownerId))->history($id);
        foreach ($proposalHistory as $index => $proposal) {
            $proposalHistory[$index]['outcome_label'] = ProposalOutcomes::OUTCOMES[$proposal['outcome']];
        }

        return [
            'status' => 'render',
            'errors' => $errors,
            'form' => ['item' => $draft, 'default_interval' => $defaultInterval, 'types' => $types],
            'picture' => normalize_item_image_url($draft['image_url'] ?? ''),
            'play_facts' => item_type_is_game($item['type'] ?? '') ? item_play_facts($draft) : '',
            'bgg_url' => $bggUrl,
            'bgg_ratings' => $ratings,
            'bgg_rating_editors' => $ratingEditors,
            'can_request_bgg_ratings' => bgg_thing_id_from_url($bggUrl) > 0,
            'uses' => $uses,
            'proposal_history' => $proposalHistory,
            'merge_candidates' => $this->mergeCandidates($items->list(), $id, $draft['Title'] ?? ''),
        ];
    }

    /** Other Items, with normalized title matches first, then by normalized title and ID. */
    private function mergeCandidates(array $items, int $id, string $title): array
    {
        $normalizeTitle = static fn (string $name) => strtolower(preg_replace('/\s+/', ' ', trim($name)));
        $currentTitle = $normalizeTitle($title);
        $candidates = [];
        foreach ($items as $item) {
            if ((int) $item['id'] === $id) {
                continue;
            }
            $candidates[] = [
                'id' => (int) $item['id'],
                'Title' => $item['Title'],
                'same_name' => $normalizeTitle($item['Title']) === $currentTitle,
            ];
        }
        usort($candidates, static fn (array $a, array $b) =>
            [!$a['same_name'], $normalizeTitle($a['Title']), $a['id']]
            <=> [!$b['same_name'], $normalizeTitle($b['Title']), $b['id']]
        );
        return $candidates;
    }
}
