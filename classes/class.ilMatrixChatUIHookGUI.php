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

require_once __DIR__ . "/../vendor/autoload.php";

use ILIAS\DI\Container;
use ILIAS\HTTP\Wrapper\WrapperFactory;
use ILIAS\Plugin\Libraries\ControllerHandler\ControllerHandler;
use ILIAS\Plugin\MatrixChat\Controller\BaseUserConfigController;
use ILIAS\Plugin\MatrixChat\Controller\ChatController;
use ILIAS\Plugin\MatrixChat\Controller\ExternalUserConfigController;
use ILIAS\Plugin\MatrixChat\Controller\LocalUserConfigController;
use ILIAS\Plugin\MatrixChat\Repository\CourseSettingsRepository;
use ILIAS\Plugin\MatrixChat\Table\ChatMemberTable;
use ILIAS\Plugin\MatrixChat\Utils\UiUtil;
use ILIAS\Refinery\Factory;
use ILIAS\User\Settings\PersonalSettingsGUI;

/**
 * @ilCtrl_isCalledBy  ilMatrixChatUIHookGUI: ilUIPluginRouterGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilObjGroupGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilGroupMembershipGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilObjectMetaDataGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilExportGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilObjCourseGroupingGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilObjectTranslationGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilObjFileUploadHandlerGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilObjCourseGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilCourseMembershipGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilConditionHandlerGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilContainerStartObjectsGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilCertificateGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilNewsTimelineGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilContainerNewsSettingsGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilCourseRegistrationGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilObjectCustomUserFieldsGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilBookingGatewayGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilCourseContentGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilBadgeManagementGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilContainerSkillGUI
 * @ilCtrl_Calls       ilMatrixChatUIHookGUI: ilLOEditorGUI
 */
class ilMatrixChatUIHookGUI extends ilUIHookPluginGUI
{
    private readonly ilMatrixChatPlugin $plugin;
    private readonly Container $dic;
    private readonly ilCtrlInterface $ctrl;
    private readonly ControllerHandler $controller_handler;
    private readonly UiUtil $ui_util;
    private readonly WrapperFactory $http_wrapper;
    private readonly Factory $refinery;
    private readonly ilAccessHandler $access;

    public function __construct()
    {
        $this->plugin = ilMatrixChatPlugin::getInstance();
        $this->dic = $this->plugin->dic;
        $this->ctrl = $this->dic->ctrl();
        $this->ui_util = new UiUtil();
        $this->http_wrapper = $this->dic->http()->wrapper();
        $this->refinery = $this->dic->refinery();
        $this->access = $this->dic->access();
        $this->controller_handler = new ControllerHandler(
            "ILIAS\Plugin\MatrixChat\Controller",
            $this->plugin->txt("general.cmd.undefined"),
            $this->plugin->txt("general.cmd.notFound"),
            $this->plugin->txt("general.plugin.requiredParameterMissing")
        );
    }

    public function modifyGUI($a_comp, $a_part, $a_par = []): void
    {
        if ($a_part !== "sub_tabs") {
            return;
        }

        /** @var ilTabsGUI $tabs */
        $tabs = $a_par["tabs"];

        if (!$tabs->hasTabs()) {
            return;
        }

        global $DIC;

        $this->injectChatTab($DIC);
        $this->injectChatUserConfigTab($DIC);

        parent::modifyGUI($a_comp, $a_part, $a_par);
    }

    public function getHTML($a_comp, $a_part, $a_par = []): array
    {
        $tpl_id = $a_par["tpl_id"] ?? null;
        $html = $a_par["html"] ?? null;

        if (!$html || !$tpl_id) {
            return $this->uiHookResponse();
        }

        return $this->uiHookResponse();
    }

    public function checkGotoHook(string $a_target): array
    {
        $parts = explode('_', $a_target);

        if ($parts[0] && $parts[0] === BaseUserConfigController::PERMANENT_LINK_ID) {
            /** @var BaseUserConfigController $user_config_controller */
            $user_config_controller = $this->controller_handler->getController(
                (int) $this->dic->user()->getAuthMode() === ilAuthUtils::AUTH_LOCAL
                    ? LocalUserConfigController::class
                    : ExternalUserConfigController::class
            );
            $user_config_controller->redirectToCommand(BaseUserConfigController::CMD_SHOW_USER_CHAT_CONFIG);
        }

        return parent::checkGotoHook($a_target);
    }

    public function executeCommand(): void
    {
        $cmd = $this->ctrl->getCmd();

        $cmd = $this->http_wrapper->query()->has(ChatMemberTable::ID . "_table_nav")
            ? ChatController::getCommand(ChatController::CMD_SHOW_CHAT_MEMBERS)
            : $cmd;

        $this->controller_handler->handleCommand($cmd);
    }

    private function injectChatUserConfigTab(Container $dic): void
    {
        $tabs = $dic->tabs();

        $cmd_class = strtolower($this->http_wrapper->query()->retrieve(
            "cmdClass",
            $this->refinery->byTrying([
                $this->refinery->kindlyTo()->string(),
                $this->refinery->always("")
            ])
        ));

        if (
            $cmd_class !== strtolower($this->plugin->cleanNamespacedCmdClass(PersonalSettingsGUI::class))
        ) {
            return;
        }

        $local_user_config_controller = LocalUserConfigController::getInstance($this->controller_handler);
        $external_user_config_controller = ExternalUserConfigController::getInstance($this->controller_handler);

        $tabs->addTab(
            BaseUserConfigController::TAB_USER_CHAT_CONFIG,
            $this->plugin->txt("config.user.title"),
            (int) $this->dic->user()->getAuthMode() === ilAuthUtils::AUTH_LOCAL
                ? $local_user_config_controller->getCommandLink(BaseUserConfigController::CMD_SHOW_USER_CHAT_CONFIG)
                : $external_user_config_controller->getCommandLink(BaseUserConfigController::CMD_SHOW_USER_CHAT_CONFIG)
        );
    }

    private function injectChatTab(Container $dic): void
    {
        $tabs = $dic->tabs();

        $ref_id = $this->http_wrapper->query()->retrieve(
            "ref_id",
            $this->refinery->byTrying([
                $this->refinery->kindlyTo()->int(),
                $this->refinery->always(null)
            ])
        );

        if (!$ref_id) {
            return;
        }

        $plugin_config = $this->plugin->getPluginConfig();

        $obj_type = ilObject::_lookupType($ref_id, true);
        if (!in_array($obj_type, $plugin_config->getSupportedObjectTypes(), true)) {
            return;
        }

        if (!$this->plugin->getObjGUIClassByType($obj_type)) {
            return;
        }

        $course_settings = CourseSettingsRepository::getInstance($this->dic->database())->read($ref_id);

        if (
            (
                $course_settings->getMatrixRoomId()
                || $this->access->checkAccess("write", "", $ref_id)
            ) && !str_starts_with($this->ctrl->getCmd(), "ChatController.")
        ) {
            $chat_controller = ChatController::getInstance($this->controller_handler);

            $tabs->addTab(
                ChatController::TAB_CHAT,
                $this->plugin->txt("chat"),
                $chat_controller->getCommandLink(ChatController::CMD_SHOW_CHAT, [
                    "ref_id" => $ref_id
                ])
            );
        }
    }

    /** @return string[] */
    protected function uiHookResponse(string $mode = ilUIHookPluginGUI::KEEP, string $html = ""): array
    {
        return ["mode" => $mode, "html" => $html];
    }
}
