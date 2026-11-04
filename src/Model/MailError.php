<?php

/**
 * This file is part of ILIAS, a powerful learning management system
 * published by ILIAS open source e-Learning e.V.
 *
 * ILIAS is licensed with the GPL-3.0,
 * see https://www.gnu.org/licenses/gpl-3.0.en.html
 * You should have received a copy of said license along with the
 * source code, too.
 *
 * If this is not the case or you just want to try ILIAS, you'll find
 * us at:
 * https://www.ilias.de
 * https://github.com/ILIAS-eLearning
 *
 *********************************************************************/

declare(strict_types=1);

namespace ILIAS\Plugin\MatrixChat\Model;

readonly class MailError
{
    public function __construct(
        private string $user_login,
        private string $error,
        private int $obj_ref_id,
        private string $template_id,
        private string $language
    ) {
    }

    public function getUserLogin(): string
    {
        return $this->user_login;
    }

    public function getError(): string
    {
        return $this->error;
    }

    public function getObjRefId(): int
    {
        return $this->obj_ref_id;
    }

    public function getTemplateId(): string
    {
        return $this->template_id;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function formatMessage(bool $without_ref_id = true): string
    {
        if ($without_ref_id) {
            return sprintf(
                "<span style='font-weight: bold;'>%s</span>: %s <span style='font-weight: bold;'>|</span> Data: template: %s, language: %s",
                $this->getUserLogin(),
                $this->getError(),
                $this->getTemplateId(),
                $this->getLanguage()
            );
        }

        return sprintf(
            "%s: %s | Data: ref-id: %s, template: %s, language: %s",
            $this->getUserLogin(),
            $this->getError(),
            $this->getObjRefId(),
            $this->getTemplateId(),
            $this->getLanguage()
        );
    }
}
