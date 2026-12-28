<?php

declare(strict_types=1);

namespace Lakeview\Filament\Library;

use Lakeview\Sdk\Lakeview;
use Lakeview\Sdk\LakeviewException;

/** The calls to Lakeview that the setup needs. It does not know Filament. */
final readonly class LakeviewAccount
{
    /** For each ability that the package needs, an action that Lakeview lists only for a token with it. */
    private const array ABILITIES = [
        'videos:read' => 'list_videos',
        'videos:write' => 'update_video_metadata',
        'uploads:read' => 'show_upload_session',
        'uploads:write' => 'start_upload_session',
    ];

    public function __construct(private Lakeview $lakeview) {}

    /**
     * @return list<string> The abilities that the token does not have.
     *
     * @throws LakeviewException When the token does not work, or Lakeview gives no clear answer.
     */
    public function missingAbilities(): array
    {
        $actions = array_column($this->lakeview->capabilities()->list()->actions, 'name');

        return array_keys(array_diff(self::ABILITIES, $actions));
    }

    /**
     * @return list<string> The sites on which the player works, for example `https://example.com`.
     *
     * @throws LakeviewException
     */
    public function allowedAddresses(): array
    {
        return $this->lakeview->team()->embedOrigins()->origins;
    }

    /** @throws LakeviewException */
    public function allowAddress(string $address): void
    {
        $this->lakeview->team()->addEmbedOrigin(['origin' => $address]);
    }
}
