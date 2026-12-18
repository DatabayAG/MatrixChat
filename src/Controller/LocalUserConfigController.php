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

use ILIAS\Plugin\MatrixChat\Form\BaseUserConfigForm;
use ILIAS\Plugin\MatrixChat\Form\LocalUserConfigForm;
use ILIAS\Plugin\MatrixChat\Form\LocalUserPasswordChangeForm;
use ILIAS\Plugin\MatrixChat\Form\PluginConfigForm;
use ILIAS\Plugin\MatrixChat\Model\MatrixUserHistory;

class LocalUserConfigController extends BaseUserConfigController
{
    public const string CMD_SHOW_PASSWORD_CHANGE = "showPasswordChange";
    public const string CMD_SAVE_PASSWORD_CHANGE = "savePasswordChange";

    public function showUserChatConfig(?BaseUserConfigForm $form = null): void
    {
        $this->checkPermission();
        $this->verifyCorrectController();
        self::buildPermanentLink(true);

        $this->injectTabs(self::TAB_USER_CHAT_CONFIG);
        $this->main_tpl->loadStandardTemplate();

        if (!$form) {
            $form = new LocalUserConfigForm(
                $this,
                $this->user,
                $this->user_config->getMatrixUserId(),
                $this->user_config->getAuthMethod(),
                $this->matrix_api->usernameAvailable($this->buildUsername())
            );

            $form->setValuesByArray(array_merge(
                $this->user_config->toArray(),
                [
                    "connectedHomeserver" => $this->plugin->getPluginConfig()->getMatrixServerUrl(),
                    "matrixUsername" => $this->buildUsername(),
                    "matrixAccount" => $this->user_config->getMatrixUserId(),
                    "authMethod" => PluginConfigForm::CREATE_ON_CONFIGURED_HOMESERVER
                ]
            ), true);
        }

        $this->renderToMainTemplate($form->getHTML());
    }

    public function saveUserChatConfig(): void
    {
        $this->checkPermission();
        $this->verifyCorrectController();

        $form = new LocalUserConfigForm(
            $this,
            $this->user,
            null,
            null,
            $this->matrix_api->usernameAvailable($this->buildUsername())
        );

        if (!$form->checkInput()) {
            $form->setValuesByPost();
            $this->showUserChatConfig($form);
            return;
        }

        $form->setValuesByPost();

        $auth_method = $form->getInput("authMethod");

        $this->user_config->setAuthMethod($form->getInput("authMethod"));

        if ($auth_method === PluginConfigForm::CREATE_ON_CONFIGURED_HOMESERVER) {
            $matrix_user_id = $this->buildMatrixUserId();
        } else {
            $matrix_user_id = $form->getInput("matrixAccount");
            $this->user_config->setMatrixUserId($matrix_user_id)->save();
        }

        $this->user_config
            ->setMatrixUserId($matrix_user_id)
            ->save();

        $this->ui_util->sendSuccess($this->plugin->txt("config.user.save.success"));

        if (!$this->matrix_user_history_repo->create(new MatrixUserHistory($this->user->getId(), $matrix_user_id))) {
            $this->logger->warning(sprintf(
                "Unable to create history entry for ilias user with id '%s' setting matrix user to '%s'",
                $this->user->getId(),
                $matrix_user_id
            ));
        }

        $result = $this->processUserRoomAddQueue($this->user);
        if ($result) {
            $this->ui_util->sendInfo($result);
        }
        $this->redirectToCommand(self::CMD_SHOW_USER_CHAT_CONFIG);
    }

    public function showPasswordChange(?LocalUserPasswordChangeForm $form = null): void
    {
        $this->checkPermission();
        $this->verifyCorrectController();

        $this->injectTabs(self::TAB_USER_CHAT_CONFIG);
        $this->main_tpl->loadStandardTemplate();

        if (!$form) {
            $form = new LocalUserPasswordChangeForm($this, $this->user_config);
        }

        $this->renderToMainTemplate($form->getHTML());
    }

    public function savePasswordChange(): void
    {
        $this->checkPermission();
        $this->verifyCorrectController();

        $form = new LocalUserPasswordChangeForm($this, $this->user_config);

        if (!$form->checkInput()) {
            $form->setValuesByPost();
            $this->showPasswordChange($form);
            return;
        }

        $form->setValuesByPost();

        $new_password = $form->getInput("new_password");
        $matrix_user_id = $this->user_config->getMatrixUserId();

        if (!$this->matrix_api->userExists($matrix_user_id)) {
            $this->ui_util->sendFailure(
                $this->plugin->txt("config.user.changeLocalUserPassword.failure.userNotExist")
            );
            $this->redirectToCommand(self::CMD_SHOW_USER_CHAT_CONFIG);
        }

        if (!$this->matrix_api->changePassword($matrix_user_id, $new_password)) {
            $this->ui_util->sendFailure($this->plugin->txt("config.user.changeLocalUserPassword.failure.general"));
            $this->redirectToCommand(self::CMD_SHOW_USER_CHAT_CONFIG);
        }

        $this->ui_util->sendSuccess($this->plugin->txt("config.user.changeLocalUserPassword.success"));
        $this->redirectToCommand(self::CMD_SHOW_USER_CHAT_CONFIG);
    }

    public function buildUsername(): string
    {
        $username = $this->plugin->getPluginConfig()->getLocalUserScheme();
        foreach ($this->plugin->getUsernameSchemeVariables() as $key => $value) {
            $username = str_replace("{" . $key . "}", $value, $username);
        }
        return $username;
    }
}
