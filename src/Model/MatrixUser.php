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

class MatrixUser
{
    private string $access_token = "";
    private string $device_id = "ilias_auth_verification";

    public function __construct(
        private readonly string $id,
        private readonly string $display_name,
        private readonly bool $exists
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getDisplayName(): string
    {
        return $this->display_name;
    }

    public function getAccessToken(): string
    {
        return $this->access_token;
    }

    public function setAccessToken(string $access_token): self
    {
        $this->access_token = $access_token;
        return $this;
    }

    public function getDeviceId(): string
    {
        return $this->device_id;
    }

    public function isExists(): bool
    {
        return $this->exists;
    }

    public function setDeviceId(string $device_id): self
    {
        $this->device_id = $device_id;
        return $this;
    }
}
