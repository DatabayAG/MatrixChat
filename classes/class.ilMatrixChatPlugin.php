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

use ILIAS\Cron\CronJob;
use ILIAS\Cron\Job\JobProvider;
use ILIAS\DI\Container;
use ILIAS\Plugin\MatrixChat\Enum\PluginAsset;
use ILIAS\Plugin\MatrixChat\Api\MatrixApi;
use ILIAS\Plugin\MatrixChat\Job\ProcessQueuedInvitesJob;
use ILIAS\Plugin\MatrixChat\Model\MatrixRoom;
use ILIAS\Plugin\MatrixChat\Model\MatrixUser;
use ILIAS\Plugin\MatrixChat\Model\PluginConfig;
use ILIAS\Plugin\MatrixChat\Model\Room\MatrixSpace;
use ILIAS\Plugin\MatrixChat\Model\UserConfig;
use ILIAS\Plugin\MatrixChat\Model\UserRoomAddQueue;
use ILIAS\Plugin\MatrixChat\Repository\CourseSettingsRepository;
use ILIAS\Plugin\MatrixChat\Repository\QueuedInvitesRepository;
use ILIAS\Plugin\MatrixChat\Setup\DBUpdateSteps;
use ILIAS\Plugin\MatrixChat\Utils\UiUtil;

require_once __DIR__ . "/../vendor/autoload.php";

class ilMatrixChatPlugin extends ilUserInterfaceHookPlugin implements JobProvider
{
    public const string ID = "mcc";

    private static ?self $instance = null;
    private ?PluginConfig $plugin_config = null;
    private readonly QueuedInvitesRepository $queued_invites_repo;
    private readonly CourseSettingsRepository $course_settings_repo;
    protected ?MatrixApi $matrix_api = null;
    public Container $dic;
    public ilSetting $settings;
    private readonly UiUtil $ui_util;
    private readonly ilObjUser $user;
    private readonly ilLogger $logger;

    public function __construct(ilDBInterface $db, ilComponentRepositoryWrite $component_repository, string $id)
    {
        global $DIC;
        $this->dic = $DIC;
        $this->settings = new ilSetting(self::class);
        $this->queued_invites_repo = QueuedInvitesRepository::getInstance($this->dic->database());
        $this->course_settings_repo = CourseSettingsRepository::getInstance($this->dic->database());
        $this->ui_util = new UiUtil();
        $this->user = $this->dic->user();
        $this->logger = $this->dic->logger()->root();
        parent::__construct($db, $component_repository, $id);
    }

    public static function getInstance(): self
    {
        if (self::$instance) {
            return self::$instance;
        }

        global $DIC;

        /** @var ilComponentFactory $component_factory */
        $component_factory = $DIC["component.factory"];
        self::$instance = $component_factory->getPlugin(self::ID);
        return self::$instance;
    }

    public function getRelativeDirectory(): string
    {
        return str_replace(ILIAS_ABSOLUTE_PATH . "/public/", "", realpath($this->getDirectory()));
    }

    public function assetsFile(PluginAsset $asset_type, string $file, bool $relative = true): string
    {
        $base_path = $relative ? $this->getRelativeDirectory() : $this->getDirectory();
        return $base_path . "/assets/" . $asset_type->value . "/" . $file;
    }

    public function getUsernameSchemeVariables(): array
    {
        $truncate_login_variable_length = $this->getPluginConfig()->getTruncateLoginVariableLength();
        $truncate_external_account_variable_length = $this->getPluginConfig()->getTruncateExternalAccountVariableLength();
        return [
            "CLIENT_ID" => CLIENT_ID,
            "LOGIN" => $truncate_login_variable_length <= 0
                ? $this->user->getLogin()
                : mb_substr(
                    $this->user->getLogin(),
                    0,
                    -$truncate_login_variable_length
                ),
            "EXTERNAL_ACCOUNT" => $truncate_external_account_variable_length <= 0
                ? $this->user->getExternalAccount()
                : mb_substr(
                    $this->user->getExternalAccount(),
                    0,
                    -$truncate_external_account_variable_length
                )
        ];
    }

    public function getRoomSchemeVariables(): array
    {
        return [
            "CLIENT_ID" => CLIENT_ID
        ];
    }

    public function getObjGUIClassByType(string $type): ?string
    {
        return match ($type) {
            "crs" => ilObjCourseGUI::class,
            "grp" => ilObjGroupGUI::class,
            default => null,
        };
    }

    public function redirectToHome(): void
    {
        global $DIC;
        $DIC->ctrl()->redirectByClass("ilDashboardGUI", "show");
    }

    public function isUserAdmin(?int $user_id = null, ?int $role_id = null): bool
    {
        $user_id ??= $this->user->getId();

        if ($role_id === null) {
            if (defined("SYSTEM_ROLE_ID")) {
                $role_id = (int) SYSTEM_ROLE_ID;
            } else {
                $role_id = 2;
            }
        }

        $role_ids = [];

        foreach ($this->dic->rbac()->review()->assignedGlobalRoles($user_id) as $id) {
            $role_ids[] = (int) $id;
        }

        return in_array($role_id, $role_ids, true);
    }

    public function isAtLeastIlias6(): bool
    {
        return version_compare(ILIAS_VERSION_NUMERIC, "6", ">=");
    }

    public function denyConfigIfPluginNotActive(): void
    {
        if (!$this->isActive()) {
            global $DIC;
            $this->ui_util->sendFailure($this->txt("general.plugin.notActivated"), true);
            $DIC->ctrl()->redirectByClass(ilObjComponentSettingsGUI::class, "view");
        }
    }

    public function getMatrixApi(): MatrixApi
    {
        if (!$this->matrix_api && $this->isActive()) {
            $this->matrix_api = new MatrixApi(
                $this->getPluginConfig(),
                200,
                $this,
                $this->logger
            );
        }
        return $this->matrix_api;
    }

    public function getPluginConfig(): PluginConfig
    {
        if (!$this->plugin_config && $this->isActive()) {
            $this->plugin_config = (new PluginConfig($this->settings))->load();
        }
        return $this->plugin_config;
    }

    public function handleEvent(string $a_component, string $a_event, $a_parameter): void
    {
        if (!in_array($a_component, ["components/ILIAS/Course", "components/ILIAS/Group"])) {
            return;
        }

        if ($a_event === "delete") {
            try {
                $matrix_api = $this->getMatrixApi();
                /**
                 * @var ilObjCourse|ilObjGroup $object
                 */
                $object = $a_parameter["object"];

                $ref_id = $object->getRefId();
                $course_settings = $this->course_settings_repo->read($ref_id);

                /*
                //ToDo: Delete room when object deleted?
                if ($course_settings->getMatrixRoomId()) {
                    $room = $matrix_api->getRoom($course_settings->getMatrixRoomId());
                    if ($room && !$matrix_api->deleteRoom($room, "Object deleted", true, true)) {
                        $this->logger->warning("Error occurred trying to delete room for object with ref_id '$ref_id' after object was deleted");
                    }
                }
                */
                if ($course_settings->getMatrixRoomId() && !$this->course_settings_repo->delete($course_settings)) {
                    $this->logger->warning("Error occurred trying to delete settings for object with ref_id '$ref_id' after object was deleted");
                    return;
                }
                foreach ($this->queued_invites_repo->readAllByRefId($ref_id) as $user_room_add_queue) {
                    if (!$this->queued_invites_repo->delete($user_room_add_queue)) {
                        $this->logger->warning("Error occurred trying to delete queued invited for object with ref_id '$ref_id' after object was deleted");
                    }
                }
            } catch (Throwable) {
                //If refID is undefined for some reason, don't cause a crash. It's not mandatory to clean up left over data.
                return;
            }
        }

        if (!in_array($a_event, ["addParticipant", "deleteParticipant", "update"], true)) {
            return;
        }

        $obj_id = (int) $a_parameter["obj_id"];

        if ($a_event === "update") {
            /**
             * @var ilObjCourse|ilObjGroup $object
             */
            $object = $a_parameter["object"];

            $old_offline_status = ilObject::lookupOfflineStatus($obj_id);
            $new_offline_status = $object->getOfflineStatus();

            if ($new_offline_status !== $old_offline_status && !$new_offline_status) {
                $user_ids = $object->getMembersObject()->getParticipants();
            } else {
                return;
            }
        } else {
            $user_ids = [(int) $a_parameter["usr_id"]];
        }

        $matrix_api = $this->getMatrixApi();

        $rooms = $this->findMatrixRoomsLinkedToObjId($obj_id, $a_event, $matrix_api);
        if ($rooms === []) {
            $this->logger->warning("Unable to continue handling event '$a_event'. No room(s) were found using the obj-id '$obj_id'");
            return;
        }

        /** @var array<string, MatrixSpace> $space_cache */
        $space_cache = [];
        foreach ($user_ids as $user_id) {
            $user = new ilObjUser($user_id);
            $user_config = (new UserConfig($user))->load();

            $matrix_user_id = $user_config->getMatrixUserId();
            if ($matrix_user_id) {
                $matrix_user = $this->getMatrixApi()->getUser($matrix_user_id);
            } else {
                $matrix_user = null;
            }

            foreach ($rooms as $obj_ref_id => $room) {
                $participants = ilParticipants::getInstance($obj_ref_id);

                $course_settings = $this->course_settings_repo->read($obj_ref_id);
                $space = null;
                if ($course_settings->getMatrixSpaceId()) {
                    if (isset($space_cache[$course_settings->getMatrixSpaceId()])) {
                        $space = $space_cache[$course_settings->getMatrixSpaceId()];
                    } else {
                        $space = $matrix_api->getSpace($course_settings->getMatrixSpaceId());
                        $space_cache[$course_settings->getMatrixSpaceId()] = $space;
                    }

                    if (!$space) {
                        $this->logger->warning(sprintf(
                            "Unable to continue handling event '%s'. Space id configured for object with ref-id '%s' but no space found.",
                            $a_event,
                            $obj_ref_id
                        ));
                    }
                }
                if ($a_event === "addParticipant" || $a_event === "update") {
                    $this->inviteParticipant(
                        $user,
                        $obj_ref_id,
                        $matrix_user,
                        $room,
                        $space,
                        $this->determinePowerLevelOfParticipant($participants, $user->getId()),
                        $a_event === "update" ? $new_offline_status : ilObject::lookupOfflineStatus($obj_id)
                    );
                }

                if ($a_event === "deleteParticipant") {
                    $this->removeParticipant(
                        $user,
                        $obj_ref_id,
                        $matrix_user,
                        $room
                    );
                }
            }
        }
    }

    /**
     * @return array<int, MatrixRoom>
     */
    private function findMatrixRoomsLinkedToObjId(int $obj_id, string $event, MatrixApi $matrix_api): array
    {
        $rooms = [];
        foreach (ilObject::_getAllReferences($obj_id) as $obj_ref_id) {
            $obj_ref_id = (int) $obj_ref_id;
            $course_settings = $this->course_settings_repo->read($obj_ref_id);
            $matrix_room_id = $course_settings->getMatrixRoomId();

            if (!$matrix_room_id) {
                $this->logger->debug("Unable to continue handling event '$event'. No Matrix-Room-ID found in setting of object with ref_id '$obj_ref_id'");
                continue;
            }

            $room = $matrix_api->getRoom($matrix_room_id);

            if (!$room) {
                $this->logger->debug("Unable to continue handling event '$event'. Matrix-Room-ID '$matrix_room_id' saved but retrieving room failed. Skipping");
                continue;
            }

            $rooms[$obj_ref_id] = $room;
        }

        return $rooms;
    }

    public function inviteParticipant(ilObjUser $user, int $obj_ref_id, ?MatrixUser $matrix_user, MatrixRoom $room, ?MatrixSpace $space, int $power_level, bool $object_offline): bool
    {
        $success = true;
        $add_to_queue = false;

        if (!$object_offline) {
            if (!$matrix_user) {
                $add_to_queue = true;
            }
        } else {
            $add_to_queue = true;
        }

        if ($add_to_queue) {
            $this->queued_invites_repo->create(new UserRoomAddQueue($user->getId(), $obj_ref_id));
        } elseif (
            !$room->isMember($matrix_user)
        ) {
            if ($space && !$this->getMatrixApi()->inviteUserToRoom($matrix_user, $space)) {
                $this->logger->warning(sprintf(
                    "Inviting matrix-user '%s' to space '%s' failed",
                    $matrix_user->getId(),
                    $space->getId()
                ));
                $success = false;
            }

            if (!$this->getMatrixApi()->inviteUserToRoom(
                $matrix_user,
                $room,
                $power_level
            )) {
                $this->logger->warning(sprintf(
                    "Inviting matrix-user '%s' to room '%s' failed",
                    $matrix_user->getId(),
                    $room->getId()
                ));
                $success = false;
            }
        }

        return $success;
    }

    private function removeParticipant(ilObjUser $user, int $obj_ref_id, ?MatrixUser $matrix_user, MatrixRoom $room): void
    {
        $user_room_add_queue = $this->queued_invites_repo->read($user->getId(), $obj_ref_id);

        if ($user_room_add_queue) {
            $this->queued_invites_repo->delete($user_room_add_queue);
        }

        if (!$matrix_user) {
            return;
        }

        if (!$this->getMatrixApi()->removeUserFromRoom(
            $matrix_user->getId(),
            $room,
            "Removed from course/group"
        )) {
            $this->logger->warning(sprintf(
                "Removing matrixuser '%s' from room '%s'. with Reason 'Removed from Course/Group object' failed.",
                $matrix_user->getId(),
                $room->getId()
            ));
        }

        $this->logger->info(sprintf(
            "Removed matrix user '%s' from room '%s'. Reason: Removed from Course/Group object.",
            $matrix_user->getId(),
            $room->getId()
        ));
    }

    public function determinePowerLevelOfParticipant(ilParticipants $participants, int $participant_id): int
    {
        $plugin_config = $this->getPluginConfig();
        $power_level = $plugin_config->isModifyParticipantPowerLevel() ? $plugin_config->getMemberPowerLevel() : 0;
        if ($participants->isTutor($participant_id)) {
            $power_level = $plugin_config->isModifyParticipantPowerLevel() ? $plugin_config->getTutorPowerLevel() : 50;
        }
        if ($participants->isAdmin($participant_id)) {
            $power_level = $plugin_config->isModifyParticipantPowerLevel() ? $plugin_config->getAdminPowerLevel() : 100;
        }
        return $power_level;
    }

    public function cleanNamespacedCmdClass(string $cmd_class): string
    {
        return str_replace(
            '\\',
            '',
            $cmd_class
        );
    }

    public function install(): void
    {
        (new DBUpdateSteps())->install($this->db);
        parent::install();
    }

    public function update(): bool
    {
        //DbUpdateSteps should be executed before the parent update so potential exceptions result in no il_plugin db changes
        (new DBUpdateSteps())->install($this->db);

        return parent::update();
    }

    protected function beforeUninstall(): bool
    {
        $this->settings->deleteAll();
        (new DBUpdateSteps())->uninstall($this->db);

        return true;
    }

    public function getCronJobInstances(): array
    {
        return [
            new ProcessQueuedInvitesJob($this->dic, $this)
        ];
    }

    /**
     * @throws Exception
     */
    public function getCronJobInstance(string $job_id): CronJob
    {
        foreach ($this->getCronJobInstances() as $cron_job_instance) {
            if ($cron_job_instance->getId() === $job_id) {
                return $cron_job_instance;
            }
        }
        throw new Exception("No cron job found with the id '$job_id'.");
    }
}
