<?php

require_once __DIR__ . '/Accounts.php';
require_once __DIR__ . '/Preferences.php';
require_once __DIR__ . '/BggRatings.php';
require_once __DIR__ . '/Types.php';
require_once __DIR__ . '/BggImports.php';

/** The owner's Settings form and initial BGG import panel. */
final class SettingsPage
{
    private Preferences $preferences;
    private BggRatings $ratings;
    private Types $types;
    private BggImports $imports;

    /** $getBggJson supplies a BoardGameGeek API response when provided. */
    public function __construct(mysqli $db, private int $ownerId, private Accounts $accounts, ?callable $getBggJson = null)
    {
        $this->preferences = new Preferences($db, $ownerId);
        $this->ratings = new BggRatings($db, $ownerId, $getBggJson);
        $this->types = new Types($db, $ownerId);
        $this->imports = new BggImports($db, $ownerId);
    }

    /**
     * Null reads the owner's page. Any array submits the form. Both paths
     * return unescaped render data.
     *
     * A submission saves the Account profile, Preferences, BGG reviewer,
     * then Type for BoardGameGeek items. Handled refusals let the remaining
     * saves proceed. Unexpected failures propagate and stop the submission.
     * Completed writes stay saved either way.
     */
    public function page(?array $post = null): array
    {
        $profile = null;
        $profileErrors = [];
        $profileMessage = null;
        $reviewerInput = null;
        $reviewerError = null;
        $reviewerMessage = null;
        $typeError = null;
        $typeChanged = false;
        if ($post !== null) {
            $submittedProfile = self::profileInput($post);
            try {
                $profile = $this->accounts->updateProfile($this->ownerId, $submittedProfile);
                $profileMessage = 'Update successful';
            } catch (AccountInvalid $invalid) {
                $profile = $submittedProfile;
                $profileErrors = $invalid->errors;
            }

            $this->savePreferences($post);

            $submittedReviewer = (string) ($post['bgg_username'] ?? '');
            try {
                $reviewerMessage = $this->ratings->setOwnReviewer($submittedReviewer);
            } catch (InvalidArgumentException | BggUnreachable $failure) {
                $reviewerInput = $submittedReviewer;
                $reviewerError = $failure->getMessage() . ' Your BoardGameGeek reviewer did not change.';
            }

            try {
                $typeChanged = $this->types->setBggDefault((string) ($post['bgg_default_type_id'] ?? ''));
            } catch (InvalidArgumentException | OutOfBoundsException $failure) {
                $typeError = $failure->getMessage();
            } catch (mysqli_sql_exception) {
                $typeError = 'Your type for BoardGameGeek items could not be saved. Please try again.';
            }
            if ($typeError !== null) {
                $typeError .= ' Your type for BoardGameGeek items did not change.';
            }
        }

        $profile ??= $this->accounts->find($this->ownerId) ?? throw new OutOfBoundsException('Account not found.');
        $preferences = $this->preferences->get();
        $storedReviewer = $this->ratings->ownReviewer();
        $selectedType = $this->types->bggDefault();
        $types = $this->types->all();
        $import = $this->imports->status();
        $import['button_label'] = $storedReviewer === null
            ? 'Name a reviewer above to import'
            : 'Import all ' . $storedReviewer . ' ratings';
        $typeMessage = null;
        if ($typeChanged) {
            $typeMessage = $selectedType === null
                ? 'You no longer have a type for BoardGameGeek items.'
                : 'Your type for BoardGameGeek items is now ' . $selectedType['name'] . '.';
        }

        return [
            'profile' => $profile,
            'preferences' => $preferences,
            'reviewer_input' => $reviewerInput ?? (string) $storedReviewer,
            'types' => $types,
            'selected_type_id' => $selectedType['id'] ?? null,
            'profile_errors' => $profileErrors,
            'profile_message' => $profileMessage,
            'reviewer_error' => $reviewerError,
            'reviewer_message' => $reviewerMessage,
            'type_error' => $typeError,
            'type_message' => $typeMessage,
            'import' => $import,
        ];
    }

    private static function profileInput(array $post): array
    {
        $profile = [];
        foreach (['first_name', 'last_name', 'email', 'username'] as $field) {
            $profile[$field] = is_scalar($post[$field] ?? null) ? (string) $post[$field] : '';
        }
        return $profile;
    }

    private function savePreferences(array $post): void
    {
        // An unchecked checkbox is absent from the submitted form.
        $this->preferences->save([
            'default_use_interval' => $post['default_use_interval'] ?? null,
            'default_snooze_days' => $post['default_snooze_days'] ?? null,
            'default_setting' => $post['default_setting'] ?? null,
            'daily_email' => isset($post['daily_email']),
            'daily_email_hour' => $post['daily_email_hour'] ?? null,
            'native_notify_enabled' => isset($post['native_notify_enabled']),
            'native_notify_hour' => $post['native_notify_hour'] ?? null,
            'native_notify_lead_days' => $post['native_notify_lead_days'] ?? null,
            'native_notify_past_due' => isset($post['native_notify_past_due']),
        ]);
    }
}
