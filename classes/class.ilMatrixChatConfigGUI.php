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

use ILIAS\DI\Container;
use ILIAS\FileUpload\FileUpload;
use ILIAS\Plugin\Libraries\ControllerHandler\ControllerHandler;
use ILIAS\Plugin\MatrixChat\Api\MatrixApi;
use ILIAS\Plugin\MatrixChat\Controller\MailTemplatesController;
use ILIAS\Plugin\MatrixChat\Enum\ServerNameDetermination;
use ILIAS\Plugin\MatrixChat\Enum\RoomCreationLocation;
use ILIAS\Plugin\MatrixChat\Form\ChatPageDesignerForm;
use ILIAS\Plugin\MatrixChat\Form\PluginConfigForm;
use ILIAS\Plugin\MatrixChat\Utils\UiUtil;

require_once __DIR__ . "/../vendor/autoload.php";

/**
 * @ilCtrl_Calls      ilMatrixChatConfigGUI: ilPropertyFormGUI
 * @ilCtrl_Calls      ilMatrixChatConfigGUI: ilAdministrationGUI
 * @ilCtrl_IsCalledBy ilMatrixChatConfigGUI: ilObjComponentSettingsGUI
 */
class ilMatrixChatConfigGUI extends ilPluginConfigGUI
{
    public const string CMD_SHOW_SETTINGS = "showSettings";
    public const string CMD_SAVE_SETTINGS = "saveSettings";

    public const string CMD_SHOW_CHAT_PAGE_DESIGNER = "showChatPageDesigner";
    public const string CMD_SAVE_CHAT_PAGE_DESIGNER = "saveChatPageDesigner";

    public const string TAB_PLUGIN_SETTINGS = "tab_plugin_settings";
    public const string TAB_CHAT_PAGE_DESIGNER = "tab_chat_page_designer";

    public const string TAB_MAIL_TEMPLATES = "tab_mail_templates";

    public const string CLEANED_VALUE = "************";

    protected ilObjUser $user;
    protected ilLogger $logger;
    protected FileUpload $upload;
    protected ilMatrixChatPlugin|ilPlugin $plugin;
    protected ilTabsGUI $tabs;
    protected Container $dic;
    protected ilGlobalTemplateInterface $main_tpl;
    protected ilLanguage $lng;
    private readonly ilCtrlInterface $ctrl;
    private readonly UiUtil $ui_util;
    private readonly MatrixApi $matrix_api;
    private readonly ControllerHandler $controller_handler;

    public function __construct()
    {
        global $DIC;
        $this->dic = $DIC;
        $this->lng = $this->dic->language();
        $this->ctrl = $this->dic->ctrl();
        $this->main_tpl = $this->dic->ui()->mainTemplate();
        $this->tabs = $this->dic->tabs();
        $this->upload = $this->dic->upload();
        $this->logger = $this->dic->logger()->root();
        $this->user = $this->dic->user();
        $this->ui_util = new UiUtil();

        /**
         * @var ilComponentFactory $component_factory
         */
        $component_factory = $this->dic["component.factory"];
        $this->plugin = $component_factory->getPlugin(ilMatrixChatPlugin::ID);

        //$this->plugin->denyConfigIfPluginNotActive();

        $this->matrix_api = $this->plugin->getMatrixApi();

        $this->controller_handler = new ControllerHandler(
            "ILIAS\Plugin\MatrixChat\Controller",
            $this->plugin->txt("general.cmd.undefined"),
            $this->plugin->txt("general.cmd.notFound"),
            $this->plugin->txt("general.plugin.requiredParameterMissing")
        );
    }

    public function showSettings(?PluginConfigForm $form = null): void
    {
        $this->injectTabs(self::TAB_PLUGIN_SETTINGS);
        if ($form === null) {
            $form = new PluginConfigForm();

            $plugin_config = $this->plugin->getPluginConfig();

            try {
                $admin_user = $this->matrix_api->getAdminUser();
                $matrix_admin_password_remove_rate_limit = $this->matrix_api->isOverrideRateLimit($admin_user);
            } catch (Throwable) {
                //Ignore, matrixApi already logged error
                $matrix_admin_password_remove_rate_limit = false;
            }

            try {
                $rest_api_user = $this->matrix_api->getRestApiUser();
                $matrix_rest_api_user_remove_rate_limit = $this->matrix_api->isOverrideRateLimit($rest_api_user);
            } catch (Throwable) {
                //Ignore, matrixApi already logged error
                $matrix_rest_api_user_remove_rate_limit = false;
            }

            $form->setValuesByArray(
                $plugin_config->toArray(["matrixAdminApiToken", "matrixRestApiUserApiToken"]) + [
                    "matrixAdminApiToken" => $plugin_config->getMatrixAdminApiToken() ? self::CLEANED_VALUE : "",
                    "matrixRestApiUserApiToken" => $plugin_config->getMatrixRestApiUserApiToken() ? self::CLEANED_VALUE : "",
                    "matrixAdminPasswordRemoveRateLimit" => $matrix_admin_password_remove_rate_limit,
                    "matrixRestApiUserRemoveRateLimit" => $matrix_rest_api_user_remove_rate_limit
                ],
                true
            );
        }

        $this->main_tpl->setContent($form->getHTML());
    }

    public function saveSettings(): void
    {
        $form = new PluginConfigForm();

        if (!$form->checkInput()) {
            $this->ui_util->sendFailure($this->plugin->txt("general.update.failed"));
            $form->setValuesByPost();
            $this->showSettings($form);
            return;
        }

        $form->setValuesByPost();

        $this->plugin->getPluginConfig()
            ->setMatrixServerUrl(rtrim($form->getInput("matrixServerUrl"), "/"))
            ->setMatrixServerNameDetermination(ServerNameDetermination::tryFrom($form->getInput("matrixServerNameDetermination")) ?? ServerNameDetermination::AUTO)
            ->setMatrixServerName($form->getInput("matrixServerName"))
            ->setTruncateLoginVariableLength((int) $form->getInput("truncateLoginVariableLength"))
            ->setTruncateExternalAccountVariableLength((int) $form->getInput("truncateExternalAccountVariableLength"))
            ->setExternalUserScheme($form->getInput("externalUserScheme"))
            ->setExternalUserOptions($form->getInput("externalUserOptions"))
            ->setLocalUserScheme($form->getInput("localUserScheme"))
            ->setLocalUserOptions($form->getInput("localUserOptions"))
            ->setRoomPrefix($form->getInput("roomPrefix"))
            ->setSupportedObjectTypes($form->getInput("supportedObjectTypes"))
            ->setEnableRoomEncryption((bool) $form->getInput("enableRoomEncryption"))
            ->setModifyParticipantPowerLevel((bool) $form->getInput("modifyParticipantPowerLevel"))
            ->setAdminPowerLevel((int) $form->getInput("adminPowerLevel"))
            ->setTutorPowerLevel((int) $form->getInput("tutorPowerLevel"))
            ->setMemberPowerLevel((int) $form->getInput("memberPowerLevel"))
            ->setRoomCreationLocation(RoomCreationLocation::from($form->getInput("roomCreationLocation")));

        $matrix_admin_api_token = $form->getInput("matrixAdminApiToken");
        if ($matrix_admin_api_token !== self::CLEANED_VALUE) {
            $this->plugin->getPluginConfig()->setMatrixAdminApiToken($matrix_admin_api_token);
        }

        $matrix_rest_api_user_api_token = $form->getInput("matrixRestApiUserApiToken");
        if ($matrix_rest_api_user_api_token !== self::CLEANED_VALUE) {
            $this->plugin->getPluginConfig()->setMatrixRestApiUserApiToken($matrix_rest_api_user_api_token);
        }

        $matrix_admin_password_remove_rate_limit = (bool) $form->getInput("matrixAdminPasswordRemoveRateLimit");
        $matrix_rest_api_user_remove_rate_limit = (bool) $form->getInput("matrixRestApiUserRemoveRateLimit");

        if ($matrix_admin_password_remove_rate_limit) {
            $matrix_admin_user = $this->matrix_api->getAdminUser();
            if ($matrix_admin_user) {
                $this->matrix_api->setOverrideRateLimit($matrix_admin_user, 0, 0);
            }
        }

        if ($matrix_rest_api_user_remove_rate_limit) {
            $matrix_rest_api_user = $this->matrix_api->getRestApiUser();
            if ($matrix_rest_api_user) {
                $this->matrix_api->setOverrideRateLimit($matrix_rest_api_user, 0, 0);
            }
        }

        $matrix_space_name = $form->getInput("matrixSpaceName");
        if ($matrix_space_name && $matrix_space_name !== $this->plugin->getPluginConfig()->getMatrixSpaceName()) {
            //Create new Matrix Space
            $space = $this->matrix_api->createSpace($matrix_space_name);
            if (!$space) {
                $this->ui_util->sendFailure(sprintf($this->plugin->txt("matrix.space.creation.failure"), $matrix_space_name), true);
                $this->ctrl->redirectByClass(self::class, self::CMD_SHOW_SETTINGS);
            }

            $this->plugin->getPluginConfig()
                ->setMatrixSpaceName($matrix_space_name)
                ->setMatrixSpaceId($space->getId());
        }

        try {
            $this->plugin->getPluginConfig()->save();
            $this->ui_util->sendSuccess($this->plugin->txt("general.update.success"), true);
        } catch (Exception $e) {
            $this->ui_util->sendFailure($this->plugin->txt($e->getMessage()), true);
        }
        $this->ctrl->redirectByClass(self::class, self::CMD_SHOW_SETTINGS);
    }

    public function showChatPageDesigner(?ChatPageDesignerForm $form = null): void
    {
        $this->injectTabs(self::TAB_CHAT_PAGE_DESIGNER);

        if ($form === null) {
            $form = new ChatPageDesignerForm();

            $form->setValuesByArray(
                $this->plugin->getPluginConfig()->toArray(["matrixAdminApiToken", "matrixRestApiUserApiToken"]),
                true
            );
        }
        $this->main_tpl->setContent($form->getHTML());
    }

    public function saveChatPageDesigner(): void
    {
        $form = new ChatPageDesignerForm();

        if (!$form->checkInput()) {
            $this->ui_util->sendFailure($this->plugin->txt("general.update.failed"));
            $form->setValuesByPost();
            $this->showChatPageDesigner($form);
            return;
        }

        $form->setValuesByPost();

        $this->plugin->getPluginConfig()
            ->setPageDesignerText($form->getInput("pageDesignerText"));

        try {
            $this->plugin->getPluginConfig()->save();
            $this->ui_util->sendSuccess($this->plugin->txt("general.update.success"), true);
        } catch (Exception $e) {
            $this->ui_util->sendFailure($this->plugin->txt($e->getMessage()), true);
        }
        $this->ctrl->redirectByClass(self::class, self::CMD_SHOW_CHAT_PAGE_DESIGNER);
    }

    public function injectTabs(?string $tab_id = null): void
    {
        $this->tabs->addTab(
            self::TAB_PLUGIN_SETTINGS,
            $this->plugin->txt("general.plugin.settings"),
            $this->ctrl->getLinkTargetByClass(self::class, self::CMD_SHOW_SETTINGS)
        );
        $this->tabs->addTab(
            self::TAB_CHAT_PAGE_DESIGNER,
            $this->plugin->txt("config.pageDesignerText.title"),
            $this->ctrl->getLinkTargetByClass(self::class, self::CMD_SHOW_CHAT_PAGE_DESIGNER)
        );

        $mail_templates_controller = MailTemplatesController::getInstance($this->controller_handler);
        $this->tabs->addTab(
            self::TAB_MAIL_TEMPLATES,
            $this->plugin->txt("config.mailTemplates.title"),
            $mail_templates_controller->getCommandLink(MailTemplatesController::CMD_SHOW_MAIL_TEMPLATES_CONFIG)
        );

        if ($tab_id) {
            $this->tabs->activateTab($tab_id);
        }
    }

    public function performCommand(string $cmd): void
    {
        $cmd = $cmd === "configure" ? $this->getDefaultCommand() : $cmd;

        if (method_exists($this, $cmd)) {
            $this->{$cmd}();
        } else {
            $this->controller_handler->handleCommand($cmd);
        }
    }

    protected function getDefaultCommand(): string
    {
        return self::CMD_SHOW_SETTINGS;
    }
}
