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

namespace ILIAS\Plugin\MatrixChat\Setup;

use ilDatabaseUpdateSteps;
use ilDBConstants;
use ilDBInterface;
use ilDBStepExecutionDB;
use ilDBStepReader;
use ILIAS\Plugin\MatrixChat\Repository\CourseSettingsRepository;
use ILIAS\Plugin\MatrixChat\Repository\MailTemplatesRepository;
use ILIAS\Plugin\MatrixChat\Repository\MatrixUserHistoryRepository;
use ILIAS\Plugin\MatrixChat\Repository\QueuedInvitesRepository;

class DBUpdateSteps implements ilDatabaseUpdateSteps
{
    public const string PREFIX = "step_";

    private ilDBInterface $db;

    public function prepare(ilDBInterface $db): void
    {
        $this->db = $db;
    }

    public function install(ilDBInterface $db): void
    {
        $this->prepare($db);

        $execution_log = new ilDBStepExecutionDB($this->db, fn() => new \DateTime());
        $step_reader = new ilDBStepReader();

        $last_started_step = $execution_log->getLastStartedStep(self::class);
        $last_finished_step = $execution_log->getLastFinishedStep(self::class);

        foreach ($step_reader->readStepNumbers(self::class, self::PREFIX) as $step) {
            if ($step <= $last_finished_step) {
                continue;
            }
            $execution_log->started(self::class, $step);
            $method = self::PREFIX . $step;
            $this->$method();
            $execution_log->finished(self::class, $step);
        }
    }

    public function uninstall(ilDBInterface $db): void
    {
        $this->prepare($db);

        $this->db->manipulateF(
            "DELETE FROM il_db_steps WHERE class = %s",
            [ilDBConstants::T_TEXT],
            [self::class]
        );

        $tables_to_drop = [
            CourseSettingsRepository::TABLE_NAME,
            MailTemplatesRepository::TABLE_NAME,
            MatrixUserHistoryRepository::TABLE_NAME,
            QueuedInvitesRepository::TABLE_NAME
        ];

        foreach ($tables_to_drop as $table_name) {
            $this->db->dropTable($table_name, false);
        }
    }

    public function step_1(): void
    {
        $table_name = "mcc_course_settings";

        if ($this->db->tableExists($table_name)) {
            return;
        }

        $this->db->createTable($table_name, [
            "course_id" => [
                "type" => ilDBConstants::T_INTEGER,
                "length" => 8,
                "notnull" => true,
            ],
            "matrix_room_id" => [
                "type" => ilDBConstants::T_TEXT,
                "length" => 92,
                "notnull" => false,
            ],
            "matrix_space_id" => [
                "type" => ilDBConstants::T_TEXT,
                "length" => 92,
                "notnull" => false
            ]
        ]);
        $this->db->addPrimaryKey($table_name, ["course_id"]);
    }

    public function step_2(): void
    {
        $table_name = "mcc_queued_invites";

        if ($this->db->tableExists($table_name)) {
            return;
        }

        $this->db->createTable($table_name, [
            "user_id" => [
                "type" => ilDBConstants::T_INTEGER,
                "length" => 8,
                "notnull" => true,
            ],
            "ref_id" => [
                "type" => ilDBConstants::T_INTEGER,
                "length" => 8,
                "notnull" => true,
            ],
        ]);
        $this->db->addPrimaryKey($table_name, ["user_id", "ref_id"]);
    }

    public function step_3(): void
    {
        $table_name = "mcc_matrix_usr_history";

        if ($this->db->tableExists($table_name)) {
            return;
        }

        $this->db->createTable($table_name, [
            "id" => [
                "type" => ilDBConstants::T_INTEGER,
                "length" => 8,
                "notnull" => true,
            ],
            "user_id" => [
                "type" => ilDBConstants::T_INTEGER,
                "length" => 8,
                "notnull" => true,
            ],
            "matrix_user_id" => [
                "type" => ilDBConstants::T_TEXT,
                "length" => 255,
                "notnull" => true,
            ],
            "created_at" => [
                "type" => ilDBConstants::T_INTEGER,
                "length" => 8,
                "notnull" => true,
            ],
        ]);
        $this->db->addPrimaryKey($table_name, ["id"]);
        $this->db->createSequence($table_name);
    }

    public function step_4(): void
    {
        $table_name = "mcc_mail_templates";

        if ($this->db->tableExists($table_name)) {
            return;
        }

        $this->db->createTable($table_name, [
            "template_id" => [
                "type" => ilDBConstants::T_TEXT,
                "length" => 64,
                "notnull" => true,
            ],
            "language" => [
                "type" => ilDBConstants::T_TEXT,
                "length" => 8,
                "notnull" => true,
            ],
            "subject" => [
                "type" => ilDBConstants::T_CLOB,
                "notnull" => true,
            ],
            "content" => [
                "type" => ilDBConstants::T_CLOB,
                "notnull" => true,
            ],
            "active" => [
                "type" => ilDBConstants::T_INTEGER,
                "length" => 1,
                "notnull" => true,
                "default" => true
            ]
        ]);
        $this->db->addPrimaryKey($table_name, ["template_id", "language"]);
    }

}
