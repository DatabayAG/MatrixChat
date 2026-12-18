<?php

/**
 * This file is part of ILIAS, a powerful learning management system
 * published by ILIAS open source e-Learning e.V.
 * ILIAS is licensed with the GPL-3.0,
 * see https://www.gnu.org/licenses/gpl-3.0.en.html
 * You should have received a copy of said license along with the
 * source code, too.
 * If this is not the case or you just want to try ILIAS, you'll find
 * us at:
 * https://www.ilias.de
 * https://github.com/ILIAS-eLearning
 *********************************************************************/

declare(strict_types=1);

namespace ILIAS\Plugin\MatrixChat\Model;

use ilMatrixChatPlugin;

class MatrixRoom
{
    private readonly ilMatrixChatPlugin $plugin;

    /** @param string[] $members */
    public function __construct(
        private readonly string $id,
        private readonly string $name,
        private readonly array $members
    ) {
        $this->plugin = ilMatrixChatPlugin::getInstance();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return string[] */
    public function getMembers(): array
    {
        return $this->members;
    }

    public function isMember(MatrixUser|string $matrix_user_or_id): bool
    {
        $matrix_user_i_d = $matrix_user_or_id instanceof MatrixUser ? $matrix_user_or_id->getId() : $matrix_user_or_id;
        return in_array($matrix_user_i_d, $this->getMembers(), true);
    }

    public function exists(): bool
    {
        return (bool) $this->plugin->getMatrixApi()->getRoom($this->getId());
    }
}
