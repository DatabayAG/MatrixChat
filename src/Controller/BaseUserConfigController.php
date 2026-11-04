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

namespace ILIAS\Plugin\MatrixChat\Controller;

use ilAuthUtils;
use ilDashboardGUI;
use ILIAS\DI\Container;
use ILIAS\Filesystem\Stream\Streams;
use ILIAS\HTTP\Services;
use ILIAS\Plugin\Libraries\ControllerHandler\BaseController;
use ILIAS\Plugin\Libraries\ControllerHandler\ControllerHandler;
use ILIAS\Plugin\MatrixChat\Api\MatrixApi;
use ILIAS\Plugin\MatrixChat\Api\MatrixApiException;
use ILIAS\Plugin\MatrixChat\Form\BaseUserConfigForm;
use ILIAS\Plugin\MatrixChat\Model\Room\MatrixSpace;
use ILIAS\Plugin\MatrixChat\Model\UserConfig;
use ILIAS\Plugin\MatrixChat\Model\UserRoomAddQueue;
use ILIAS\Plugin\MatrixChat\Repository\CourseSettingsRepository;
use ILIAS\Plugin\MatrixChat\Repository\MatrixUserHistoryRepository;
use ILIAS\Plugin\MatrixChat\Repository\QueuedInvitesRepository;
use ILIAS\Plugin\MatrixChat\Utils\UiUtil;
use ILIAS\User\Settings\PersonalSettingsGUI;
use ilLanguage;
use ilLink;
use ilLogger;
use ilMatrixChatPlugin;
use ilMatrixChatUIHookGUI;
use ilObject;
use ilObjUser;
use ilParticipants;
use ilRepositoryGUI;
use ilTabsGUI;
use ilUIPluginRouterGUI;

abstract class BaseUserConfigController extends BaseController
{
    public const string PERMANENT_LINK_ID = "matrixChatConfig";

    public const string TAB_USER_CHAT_CONFIG = "user-chat-config";
    public const string CMD_SHOW_USER_CHAT_CONFIG = "showUserChatConfig";
    public const string CMD_SAVE_USER_CHAT_CONFIG = "saveUserChatConfig";
    public const string CMD_RESET_ACCOUNT_SETTINGS = "resetAccountSettings";
    public const string AJAX_CMD_CHECK_EXTERNAL_ACCOUNT = "ajaxCheckExternalAccount";
    protected UserConfig $user_config;
    protected ilObjUser $user;
    protected ilTabsGUI $tabs;
    protected ilMatrixChatPlugin $plugin;
    protected MatrixApi $matrix_api;
    protected ilLogger $logger;
    private readonly Services $http;
    protected QueuedInvitesRepository $queued_invites_repo;
    protected CourseSettingsRepository $course_settings_repo;
    private readonly ilLanguage $lng;
    protected MatrixUserHistoryRepository $matrix_user_history_repo;
    protected UiUtil $ui_util;

    public function __construct(Container $dic, ControllerHandler $controller_handler)
    {
        parent::__construct($dic, $controller_handler);

        $this->lng = $this->dic->language();
        $this->user = $this->dic->user();
        $this->tabs = $this->dic->tabs();
        $this->plugin = ilMatrixChatPlugin::getInstance();
        $this->user_config = (new UserConfig($this->user))->load();
        $this->matrix_api = $this->plugin->getMatrixApi();
        $this->logger = $this->dic->logger()->root();
        $this->http = $this->dic->http();
        $this->queued_invites_repo = new QueuedInvitesRepository($this->dic->database());
        $this->course_settings_repo = new CourseSettingsRepository($this->dic->database());
        $this->matrix_user_history_repo = new MatrixUserHistoryRepository($this->dic->database());
        $this->ui_util = new UiUtil($this->dic);
    }

    protected function verifyCorrectController(): void
    {
        if ($this instanceof LocalUserConfigController && (int) $this->user->getAuthMode(true) !== ilAuthUtils::AUTH_LOCAL) {
            $external_user_config_controller = ExternalUserConfigController::getInstance($this->controller_handler);
            $external_user_config_controller->redirectToCommand(self::CMD_SHOW_USER_CHAT_CONFIG);
        }

        if ($this instanceof ExternalUserConfigController && (int) $this->user->getAuthMode(true) === ilAuthUtils::AUTH_LOCAL) {
            $local_user_config_controller = LocalUserConfigController::getInstance($this->controller_handler);
            $local_user_config_controller->redirectToCommand(self::CMD_SHOW_USER_CHAT_CONFIG);
        }
    }

    public function checkPermission(bool $redirect_to_home_on_fail = true): bool
    {
        $has_access = !$this->user->isAnonymous() && $this->user->getActive();

        if (!$has_access && $redirect_to_home_on_fail) {
            $this->ui_util->sendFailure($this->lng->txt("permission_denied"));
            $this->plugin->redirectToHome();
        }

        return $has_access;
    }

    public function processUserRoomAddQueue(ilObjUser $user): ?string
    {
        $user_config = (new UserConfig($user))->load();

        if (!$user_config->getMatrixUserId()) {
            return null;
        }

        $matrix_user = $this->matrix_api->getUser($user_config->getMatrixUserId());

        $result_text = $this->plugin->txt("matrix.user.queue.inviteProcessResult");

        $process_results = [];

        /** @var array<string, MatrixSpace> $space_cache */
        $space_cache = [];
        foreach ($this->queued_invites_repo->readAllByUserId($user->getId()) as $user_room_add_queue) {
            if (!ilObject::_exists($user_room_add_queue->getRefId(), true)) {
                $this->logger->warning(sprintf(
                    "Unable to continue processing queue entry of user with id '%s' to object with ref-id '%s'. Object does not exist",
                    $user->getId(),
                    $user_room_add_queue->getRefId()
                ));
                $this->queued_invites_repo->delete($user_room_add_queue);
                continue;
            }

            if (ilObject::lookupOfflineStatus(ilObject::_lookupObjId($user_room_add_queue->getRefId()))) {
                //Don't process queue entries for objects that are offline
                continue;
            }

            $course_settings = $this->course_settings_repo->read($user_room_add_queue->getRefId());
            $participants = ilParticipants::getInstance($user_room_add_queue->getRefId());

            if (!ilParticipants::_isParticipant($user_room_add_queue->getRefId(), $user->getId())) {
                $this->logger->warning(sprintf(
                    "Unable to continue processing queue entry of user with id '%s' to object with ref-id '%s'. User is not a participant of this object",
                    $user->getId(),
                    $user_room_add_queue->getRefId()
                ));
                $this->queued_invites_repo->delete($user_room_add_queue);
                continue;
            }

            if ($course_settings->getMatrixRoomId()) {
                $room = $this->matrix_api->getRoom($course_settings->getMatrixRoomId());

                $space = null;
                if ($course_settings->getMatrixSpaceId()) {
                    if (isset($space_cache[$course_settings->getMatrixSpaceId()])) {
                        $space = $space_cache[$course_settings->getMatrixSpaceId()];
                    } else {
                        $space = $this->matrix_api->getSpace($course_settings->getMatrixSpaceId());
                        $space_cache[$course_settings->getMatrixSpaceId()] = $space;
                    }

                    if (!$space) {
                        $this->logger->error("Unable to get space for object with ref-id '{$course_settings->getCourseId()}'");
                        continue;
                    }
                }

                if (!$room) {
                    continue;
                }

                if (!$room->isMember($matrix_user)) {
                    $invited = $this->plugin->inviteParticipant(
                        $user,
                        $user_room_add_queue->getRefId(),
                        $matrix_user,
                        $room,
                        $space,
                        $this->plugin->determinePowerLevelOfParticipant($participants, $user->getId()),
                        false
                    );

                    $this->ctrl->setParameterByClass(ilRepositoryGUI::class, "ref_id", $course_settings->getCourseId());
                    $object_link = $this->ctrl->getLinkTargetByClass(ilRepositoryGUI::class, "view");

                    $process_results[] = sprintf(
                        "<tr><td>%s</td><td><a href='%s'>%s</a></td><td>%s</td></tr>",
                        $this->lng->txt(ilObject::_lookupType($course_settings->getCourseId(), true)),
                        $object_link,
                        ilObject::_lookupTitle(ilObject::_lookupObjId($course_settings->getCourseId())),
                        $room->getName()
                    );
                } else {
                    $this->queued_invites_repo->delete($user_room_add_queue);
                }
            }
        }
        if ($process_results === []) {
            return "";
        }
        return sprintf($result_text, implode("\n", $process_results));
    }

    abstract public function showUserChatConfig(?BaseUserConfigForm $form = null): void;

    abstract public function saveUserChatConfig(): void;

    abstract public function buildUsername(): string;

    public function resetAccountSettings(): void
    {
        $old_matrix_user_id = $this->user_config->getMatrixUserId();
        $matrix_user = $this->matrix_api->getUser($old_matrix_user_id);

        foreach ($this->course_settings_repo->readAll() as $course_setting) {
            if (!$course_setting->getMatrixRoomId()) {
                //No need to remove user from room because no room configured
                continue;
            }

            $matrix_room = $this->matrix_api->getRoom($course_setting->getMatrixRoomId());
            if (!$matrix_room) {
                //No need to remove user from room because no room found
                continue;
            }

            if ($matrix_room->isMember($matrix_user)) {
                $reason = "Removed Matrix-Account from ILIAS-Plattform";
                if (!$this->matrix_api->removeUserFromRoom($matrix_user->getId(), $matrix_room, $reason)) {
                    $this->logger->warning(sprintf(
                        "Removing user '%s' from room '%s' for reason '%s' failed.",
                        $matrix_user->getId(),
                        $matrix_room->getId(),
                        $reason
                    ));
                }

                //If no entry in the queue exists anymore,
                //create a new one so the user gets re-added to the matrix room once the matrix-account is configured again
                if (
                    !$this->queued_invites_repo->exists($this->user->getId(), $course_setting->getCourseId())
                    && !$this->queued_invites_repo->create(new UserRoomAddQueue(
                        $this->user->getId(),
                        $course_setting->getCourseId()
                    ))
                ) {
                    $this->logger->warning(sprintf(
                        "ILIAS-User with id '%s' (matrix: '%s') could not be added back to queue after removing user from room '%s' when user reset matrix-account settings",
                        $this->user->getId(),
                        $matrix_user->getId(),
                        $matrix_room->getId()
                    ));
                }
            }

            $status_of_user_in_room = $this->matrix_api->getStatusOfUserInRoom(
                $matrix_room,
                $matrix_user->getId()
            );

            if ($status_of_user_in_room === ChatController::USER_STATUS_INVITE && !$this->matrix_api->removeUserFromRoom(
                $matrix_user->getId(),
                $matrix_room,
                "Invite redacted because Matrix-Account of user was reset"
            )) {
                $this->logger->warning(sprintf(
                    "Error occurred while trying to remove invited user '%s' from room '%s' after matrix-account of user was reset",
                    $matrix_user->getId(),
                    $matrix_room->getId()
                ));
            }
        }

        $this->user_config
            ->setMatrixUserId("")
            ->setAuthMethod("")
            ->save();

        $this->ui_util->sendSuccess($this->plugin->txt("config.user.resetAccountSettings.success"));
        $this->redirectToCommand(self::CMD_SHOW_USER_CHAT_CONFIG);
    }

    public function injectTabs(string $selected_tab_id): void
    {
        $this->main_tpl->setTitle($this->lng->txt('personal_settings'));

        $this->tabs->clearTargets();
        $this->tabs->setBackTarget(
            $this->lng->txt("back"),
            $this->ctrl->getLinkTargetByClass(
                [ilDashboardGUI::class, PersonalSettingsGUI::class],
                "show"
            ),
        );
        $this->tabs->setForcePresentationOfSingleTab(true);

        $this->tabs->addTab(
            self::TAB_USER_CHAT_CONFIG,
            $this->plugin->txt("config.user.title"),
            $this->getCommandLink(self::CMD_SHOW_USER_CHAT_CONFIG)
        );

        $this->tabs->activateTab($selected_tab_id);
    }

    public function ajaxCheckExternalAccount(): void
    {
        $content = [
            "message" => [
                "failure" => "",
                "success" => "",
                "info" => ""
            ],
            "result" => "success"
        ];

        if (!$this->checkPermission(false)) {
            $content["message"]["failure"] = $this->lng->txt("permission_denied");
            $response = $this->http->response()->withBody(Streams::ofString(json_encode(
                $content,
                JSON_THROW_ON_ERROR
            )));
            $this->http->saveResponse($response);
            $this->http->sendResponse();
            $this->http->close();
        }

        $post = json_decode(file_get_contents("php://input"), true);

        $matrix_user_id = $post["matrixUserId"] ?? null;

        if (!$matrix_user_id) {
            $content["message"]["failure"] = $this->plugin->txt("config.user.externalMatrixUserLookup.missingMatrixUserIdInPost");
            $response = $this->http->response()->withBody(Streams::ofString(json_encode(
                $content,
                JSON_THROW_ON_ERROR
            )));
            $this->http->saveResponse($response);
            $this->http->sendResponse();
            $this->http->close();
        }
        try {
            $profile_data = $this->matrix_api->getMatrixUserProfile($matrix_user_id);
            $content["message"]["success"] = $this->plugin->txt("config.user.externalMatrixUserLookup.success");
        } catch (MatrixApiException $e) {
            switch ($e->getErrorCode()) {
                case "M_FORBIDDEN":
                    $content["message"]["failure"] = $this->plugin->txt("config.user.externalMatrixUserLookup.failure.lookupDisabled");
                    $this->logger->info("Unable to lookup profile for user {$matrix_user_id}. Federation lookup disabled");
                    break;
                case "M_NOT_FOUND":
                    $content["message"]["failure"] = sprintf(
                        $this->plugin->txt("config.user.externalMatrixUserLookup.failure.notExist"),
                        $matrix_user_id
                    );
                    $this->logger->info("Unable to lookup profile for user $matrix_user_id. Profile does not exist");
                    break;
                default:
                    $content["message"]["failure"] = $this->plugin->txt("config.user.externalMatrixUserLookup.failure.unknown");
                    $this->logger->info(sprintf(
                        "Unable to lookup profile for user %s. Unexpected exception. Error-Code: %s. Ex.: %s",
                        $matrix_user_id,
                        $e->getErrorCode(),
                        $e->getMessage()
                    ));
                    break;
            }

            $content["message"]["info"] = sprintf(
                $this->plugin->txt("config.user.externalMatrixUserLookup.info"),
                $this->plugin->txt("config.user.resetAccountSettings")
            );
        }

        $content["result"] = $content["message"]["failure"] === "" ? "success" : "failure";

        $response = $this->http->response()->withBody(Streams::ofString(json_encode($content, JSON_THROW_ON_ERROR)));
        $this->http->saveResponse($response);
        $this->http->sendResponse();
        $this->http->close();
    }

    public static function buildPermanentLink(bool $add_to_global_page = false): string
    {
        if ($add_to_global_page) {
            global $DIC;
            $DIC->ui()->mainTemplate()->setPermanentLink(self::PERMANENT_LINK_ID, null);
        }

        return ilLink::_getStaticLink(null, self::PERMANENT_LINK_ID);
    }

    protected function buildMatrixUserId(): string
    {
        return "@{$this->buildUsername()}:{$this->plugin->getPluginConfig()->getMatrixServerName()}";
    }

    public function getCtrlClassesForCommand(string $cmd): array
    {
        return [ilUIPluginRouterGUI::class, ilMatrixChatUIHookGUI::class];
    }
}
