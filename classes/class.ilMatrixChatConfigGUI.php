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
    protected ilGlobalTemplateInterface $mainTpl;
    protected ilLanguage $lng;
    private readonly ilCtrlInterface $ctrl;
    private readonly UiUtil $uiUtil;
    private readonly MatrixApi $matrixApi;
    private readonly ControllerHandler $controllerHandler;

    public function __construct()
    {
        global $DIC;
        $this->dic = $DIC;
        $this->lng = $this->dic->language();
        $this->ctrl = $this->dic->ctrl();
        $this->mainTpl = $this->dic->ui()->mainTemplate();
        $this->tabs = $this->dic->tabs();
        $this->upload = $this->dic->upload();
        $this->logger = $this->dic->logger()->root();
        $this->user = $this->dic->user();
        $this->uiUtil = new UiUtil();

        /**
         * @var ilComponentFactory $componentFactory
         */
        $componentFactory = $this->dic["component.factory"];
        $this->plugin = $componentFactory->getPlugin(ilMatrixChatPlugin::ID);

        //$this->plugin->denyConfigIfPluginNotActive();

        $this->matrixApi = $this->plugin->getMatrixApi();

        $this->controllerHandler = new ControllerHandler(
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

            $pluginConfig = $this->plugin->getPluginConfig();

            try {
                $adminUser = $this->matrixApi->getAdminUser();
                $matrixAdminPasswordRemoveRateLimit = $this->matrixApi->isOverrideRateLimit($adminUser);
            } catch (Throwable) {
                //Ignore, matrixApi already logged error
                $matrixAdminPasswordRemoveRateLimit = false;
            }

            try {
                $restApiUser = $this->matrixApi->getRestApiUser();
                $matrixRestApiUserRemoveRateLimit = $this->matrixApi->isOverrideRateLimit($restApiUser);
            } catch (Throwable) {
                //Ignore, matrixApi already logged error
                $matrixRestApiUserRemoveRateLimit = false;
            }

            $form->setValuesByArray(
                $pluginConfig->toArray(["matrixAdminApiToken", "matrixRestApiUserApiToken"]) + [
                    "matrixAdminApiToken" => $pluginConfig->getMatrixAdminApiToken() ? self::CLEANED_VALUE : "",
                    "matrixRestApiUserApiToken" => $pluginConfig->getMatrixRestApiUserApiToken() ? self::CLEANED_VALUE : "",
                    "matrixAdminPasswordRemoveRateLimit" => $matrixAdminPasswordRemoveRateLimit,
                    "matrixRestApiUserRemoveRateLimit" => $matrixRestApiUserRemoveRateLimit
                ],
                true
            );
        }

        $this->mainTpl->setContent($form->getHTML());
    }

    public function saveSettings(): void
    {
        $form = new PluginConfigForm();

        if (!$form->checkInput()) {
            $this->uiUtil->sendFailure($this->plugin->txt("general.update.failed"));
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

        $matrixAdminApiToken = $form->getInput("matrixAdminApiToken");
        if ($matrixAdminApiToken !== self::CLEANED_VALUE) {
            $this->plugin->getPluginConfig()->setMatrixAdminApiToken($matrixAdminApiToken);
        }

        $matrixRestApiUserApiToken = $form->getInput("matrixRestApiUserApiToken");
        if ($matrixRestApiUserApiToken !== self::CLEANED_VALUE) {
            $this->plugin->getPluginConfig()->setMatrixRestApiUserApiToken($matrixRestApiUserApiToken);
        }

        $matrixAdminPasswordRemoveRateLimit = (bool) $form->getInput("matrixAdminPasswordRemoveRateLimit");
        $matrixRestApiUserRemoveRateLimit = (bool) $form->getInput("matrixRestApiUserRemoveRateLimit");

        if ($matrixAdminPasswordRemoveRateLimit) {
            $matrixAdminUser = $this->matrixApi->getAdminUser();
            if ($matrixAdminUser) {
                $this->matrixApi->setOverrideRateLimit($matrixAdminUser, 0, 0);
            }
        }

        if ($matrixRestApiUserRemoveRateLimit) {
            $matrixRestApiUser = $this->matrixApi->getRestApiUser();
            if ($matrixRestApiUser) {
                $this->matrixApi->setOverrideRateLimit($matrixRestApiUser, 0, 0);
            }
        }

        $matrixSpaceName = $form->getInput("matrixSpaceName");
        if ($matrixSpaceName && $matrixSpaceName !== $this->plugin->getPluginConfig()->getMatrixSpaceName()) {
            //Create new Matrix Space
            $space = $this->matrixApi->createSpace($matrixSpaceName);
            if (!$space) {
                $this->uiUtil->sendFailure(sprintf($this->plugin->txt("matrix.space.creation.failure"), $matrixSpaceName), true);
                $this->ctrl->redirectByClass(self::class, self::CMD_SHOW_SETTINGS);
            }

            $this->plugin->getPluginConfig()
                ->setMatrixSpaceName($matrixSpaceName)
                ->setMatrixSpaceId($space->getId());
        }

        try {
            $this->plugin->getPluginConfig()->save();
            $this->uiUtil->sendSuccess($this->plugin->txt("general.update.success"), true);
        } catch (Exception $e) {
            $this->uiUtil->sendFailure($this->plugin->txt($e->getMessage()), true);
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
        $this->mainTpl->setContent($form->getHTML());
    }

    public function saveChatPageDesigner(): void
    {
        $form = new ChatPageDesignerForm();

        if (!$form->checkInput()) {
            $this->uiUtil->sendFailure($this->plugin->txt("general.update.failed"));
            $form->setValuesByPost();
            $this->showChatPageDesigner($form);
            return;
        }

        $form->setValuesByPost();

        $this->plugin->getPluginConfig()
            ->setPageDesignerText($form->getInput("pageDesignerText"));

        try {
            $this->plugin->getPluginConfig()->save();
            $this->uiUtil->sendSuccess($this->plugin->txt("general.update.success"), true);
        } catch (Exception $e) {
            $this->uiUtil->sendFailure($this->plugin->txt($e->getMessage()), true);
        }
        $this->ctrl->redirectByClass(self::class, self::CMD_SHOW_CHAT_PAGE_DESIGNER);
    }

    public function injectTabs(?string $tabId = null): void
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

        $mailTemplatesController = MailTemplatesController::getInstance($this->controllerHandler);
        $this->tabs->addTab(
            self::TAB_MAIL_TEMPLATES,
            $this->plugin->txt("config.mailTemplates.title"),
            $mailTemplatesController->getCommandLink(MailTemplatesController::CMD_SHOW_MAIL_TEMPLATES_CONFIG)
        );

        if ($tabId) {
            $this->tabs->activateTab($tabId);
        }
    }

    public function performCommand(string $cmd): void
    {
        $cmd = $cmd === "configure" ? $this->getDefaultCommand() : $cmd;

        if (method_exists($this, $cmd)) {
            $this->{$cmd}();
        } else {
            $this->controllerHandler->handleCommand($cmd);
        }
    }

    protected function getDefaultCommand(): string
    {
        return self::CMD_SHOW_SETTINGS;
    }
}
