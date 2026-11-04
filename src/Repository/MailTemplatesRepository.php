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

namespace ILIAS\Plugin\MatrixChat\Repository;

use ilDBConstants;
use ilDBInterface;
use ILIAS\Plugin\MatrixChat\Controller\MailTemplatesController;
use ILIAS\Plugin\MatrixChat\Model\MailTemplate;
use ilLanguage;
use ilMatrixChatPlugin;

class MailTemplatesRepository
{
    private static ?MailTemplatesRepository $instance = null;
    protected ilDBInterface $db;

    protected const string TABLE_NAME = "mcc_mail_templates";

    /** @var string[] */
    private readonly array $available_languages;
    private readonly ilLanguage $lng;

    public function __construct(?ilDBInterface $db = null, ?array $available_languages = null)
    {
        global $DIC;

        if ($db) {
            $this->db = $db;
        } else {
            $this->db = $DIC->database();
        }

        $this->lng = $DIC->language();
        if (!$available_languages) {
            $available_languages = $DIC->language()->getInstalledLanguages();
        }
        $this->available_languages = $available_languages;
    }

    public static function getInstance(?ilDBInterface $db = null, ?array $available_languages = null): self
    {
        if (self::$instance) {
            return self::$instance;
        }
        return self::$instance = new self($db, $available_languages);
    }

    public function exists(string $template_id, string $language): bool
    {
        $result = $this->db->queryF(
            "SELECT 1 AS exist FROM " . self::TABLE_NAME . " WHERE template_id = %s AND language = %s",
            [ilDBConstants::T_TEXT, ilDBConstants::T_TEXT],
            [$template_id, $language]
        );

        return (bool) $this->db->fetchAssoc($result);
    }

    public function save(MailTemplate $mail_template): bool
    {
        if ($this->exists($mail_template->getTemplateId(), $mail_template->getLanguage())) {
            $mail_template->setExists(true);
            return $this->db->manipulateF(
                "UPDATE " . self::TABLE_NAME . " SET "
                    . "subject = %s, "
                    . "content = %s, "
                    . "active = %s "
                    . "WHERE template_id = %s AND language = %s",
                [
                        ilDBConstants::T_CLOB,
                        ilDBConstants::T_CLOB,
                        ilDBConstants::T_INTEGER,
                        ilDBConstants::T_TEXT,
                        ilDBConstants::T_TEXT,
                    ],
                [
                        $mail_template->getSubject(),
                        $mail_template->getContent(),
                        $mail_template->isActive(),
                        $mail_template->getTemplateId(),
                        $mail_template->getLanguage()
                    ]
            ) === 1;
        }

        $result = $this->db->manipulateF(
            "INSERT INTO " . self::TABLE_NAME . " (template_id, language, subject, content, active) VALUES (%s, %s, %s, %s, %s)",
            [
                    ilDBConstants::T_TEXT,
                    ilDBConstants::T_TEXT,
                    ilDBConstants::T_CLOB,
                    ilDBConstants::T_CLOB,
                    ilDBConstants::T_INTEGER
                ],
            [
                    $mail_template->getTemplateId(),
                    $mail_template->getLanguage(),
                    $mail_template->getSubject(),
                    $mail_template->getContent(),
                    $mail_template->isActive(),
                ]
        ) === 1;

        $mail_template->setExists($result);
        return $result;
    }

    public function read(string $template_id, string $language, bool $return_new_on_not_found = true): ?MailTemplate
    {
        if ($return_new_on_not_found && !$this->exists($template_id, $language)) {
            return $this->constructFallbackNewMailTemplate(
                $template_id,
                $language
            );
        }
        $result = $this->db->queryF(
            "SELECT * FROM " . self::TABLE_NAME . " WHERE template_id = %s AND language = %s",
            [ilDBConstants::T_TEXT, ilDBConstants::T_TEXT],
            [$template_id, $language]
        );

        $data = $this->db->fetchAssoc($result);
        if (!$data) {
            return null;
        }

        return $this->map($data);
    }

    /** @return array<string, array<string, MailTemplate>> */
    public function readAllMappedByLanguageAndTemplateId(bool $add_missing = true): array
    {
        $result = $this->db->query("SELECT * FROM " . self::TABLE_NAME);

        /** @var MailTemplate[] $data */
        $data = [];
        while ($row = $this->db->fetchAssoc($result)) {
            $data[] = $this->map($row);
        }

        /** @var array<string, array<string, MailTemplate>> $language_mapped_data */
        $language_mapped_data = [];
        foreach ($data as $mail_template) {
            $language_mapped_data[$mail_template->getLanguage()][$mail_template->getTemplateId()] = $mail_template;
        }

        if (!$add_missing) {
            return $language_mapped_data;
        }

        foreach ($this->available_languages as $language) {
            if (!array_key_exists($language, $language_mapped_data)) {
                foreach (MailTemplatesController::SUPPORTED_TEMPLATES as $template_id) {
                    $language_mapped_data[$language][$template_id] = $this->constructFallbackNewMailTemplate(
                        $template_id,
                        $language
                    );
                }
            } else {
                foreach (MailTemplatesController::SUPPORTED_TEMPLATES as $template_id) {
                    if (!array_key_exists($template_id, $language_mapped_data[$language])) {
                        $language_mapped_data[$language][$template_id] = $this->constructFallbackNewMailTemplate(
                            $template_id,
                            $language
                        );
                    }
                }
            }
        }

        return $language_mapped_data;
    }

    private function constructFallbackNewMailTemplate(string $template_id, string $language): MailTemplate
    {
        $fallback_text = $this->lng->txtlng("ui_uihk_" . ilMatrixChatPlugin::ID, "ui_uihk_mcc_config.mailTemplates.template.$template_id", $language);
        return new MailTemplate(
            $template_id,
            $language,
            $fallback_text,
            $fallback_text
        );
    }

    private function map(array $row): MailTemplate
    {
        return new MailTemplate(
            $row["template_id"],
            $row["language"],
            $row["subject"],
            $row["content"],
            true,
            (bool) $row["active"]
        );
    }
}
