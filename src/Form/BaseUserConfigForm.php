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

namespace ILIAS\Plugin\MatrixChat\Form;

use ilGlobalTemplateInterface;
use ILIAS\DI\Container;
use ILIAS\Plugin\MatrixChat\Enum\PluginAsset;
use ILIAS\Plugin\MatrixChat\Controller\BaseUserConfigController;
use ILIAS\Plugin\MatrixChat\Utils\UiUtil;
use ilMatrixChatPlugin;
use ilObjUser;
use ilPropertyFormGUI;
use ilRadioGroupInputGUI;
use ilRadioOption;
use ilTextInputGUI;

abstract class BaseUserConfigForm extends ilPropertyFormGUI
{
    protected ilMatrixChatPlugin $plugin;
    protected ilGlobalTemplateInterface $main_tpl;
    protected Container $dic;
    protected UiUtil $ui_util;

    public function __construct(
        protected BaseUserConfigController $controller,
        ilObjUser $user,
        protected ?string $matrix_account_id = null,
        ?string $selected_account_option = null,
        protected bool $username_available = false
    ) {
        global $DIC;
        parent::__construct();
        $this->dic = $DIC;
        $this->ui_util = new UiUtil($this->dic);
        $this->plugin = ilMatrixChatPlugin::getInstance();
        $this->main_tpl = $this->dic->ui()->mainTemplate();
        $this->main_tpl->addCss($this->plugin->assetsFile(PluginAsset::CSS, "userConfigForm.css"));

        $this->setTitle($this->plugin->txt("config.user.generalSettings"));
        $this->setFormAction($this->controller->getCommandLink(
            BaseUserConfigController::CMD_SHOW_USER_CHAT_CONFIG,
            [],
            true
        ));

        $this->main_tpl->addOnLoadCode(
            "initUserConfigForm(" . json_encode([
                "actions" => [
                    "checkAccountOnMatrixServer" => $this->controller->getCommandLink(
                        BaseUserConfigController::AJAX_CMD_CHECK_EXTERNAL_ACCOUNT
                    ) . "&cmdMode=asynch"
                ],
                "translation" => [
                    "checkAccountOnMatrixServer" => $this->plugin->txt("config.user.externalMatrixUserLookup.checkAccountOnMatrixServer")
                ]
            ], JSON_THROW_ON_ERROR) . ");"
        );

        $this->main_tpl->addJavaScript($this->plugin->assetsFile(PluginAsset::JS, "userConfigForm.js"));

        if (!$this->matrix_account_id) {
            $this->ui_util->sendFailure($this->plugin->txt("matrix.user.accountFoundButNotLinked"), false);
        } elseif ($this->username_available) {
            $this->ui_util->sendInfo(sprintf(
                $this->plugin->txt("matrix.user.accountNotFoundButLinked"),
                $this->matrix_account_id
            ), false);
            //$this->ui_util->sendInfo($this->plugin->txt("matrix.user.accountNotFound"), false);
        }

        if ($this->matrix_account_id && !$this->onAuthenticated($selected_account_option)) {
            return;
        }

        $matrix_auth_method = new ilRadioGroupInputGUI($this->plugin->txt("config.user.authMethod"), "authMethod");
        $matrix_auth_method->setRequired(true);

        if (in_array(
            PluginConfigForm::CREATE_ON_CONFIGURED_HOMESERVER,
            $this instanceof LocalUserConfigForm
                ? $this->plugin->getPluginConfig()->getLocalUserOptions()
                : $this->plugin->getPluginConfig()->getExternalUserOptions(),
            true
        )) {
            $matrix_auth_method->addOption($this->getCreateOnConfiguredHomeserverOption());
        }

        if (in_array(
            PluginConfigForm::SPECIFY_OTHER_MATRIX_ACCOUNT,
            $this instanceof LocalUserConfigForm
                ? $this->plugin->getPluginConfig()->getLocalUserOptions()
                : $this->plugin->getPluginConfig()->getExternalUserOptions(),
            true
        )) {
            $matrix_auth_method->addOption($this->getSpecifyOtherMatrixAccountOption());
        }

        $this->addItem($matrix_auth_method);

        $this->showCommandButton();
    }

    public function getConnectedMatrixHomeserverInput(): ilTextInputGUI
    {
        $connected_matrix_homeserver = new ilTextInputGUI(
            $this->plugin->txt("config.user.method.createOnConfiguredHomeserver.connectedHomeserver"),
            "connectedHomeserver"
        );
        $connected_matrix_homeserver->setDisabled(true);
        return $connected_matrix_homeserver;
    }

    public function getMatrixAccountInput(
        string $translation_key,
        string $post_var,
        bool $disabled = false
    ): ilTextInputGUI {
        $matrix_account = new ilTextInputGUI(
            $this->plugin->txt($translation_key),
            $post_var
        );
        $matrix_account->setDisabled($disabled);
        $matrix_account->setRequired(true);
        return $matrix_account;
    }

    abstract protected function showCommandButton(bool $reset = false): void;

    abstract protected function getCreateOnConfiguredHomeserverOption(): ilRadioOption;

    abstract protected function getSpecifyOtherMatrixAccountOption(): ilRadioOption;

    abstract protected function onAuthenticated(string $selected_account_option): bool;
}
