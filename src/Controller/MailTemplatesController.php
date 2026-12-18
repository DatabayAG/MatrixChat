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

namespace ILIAS\Plugin\MatrixChat\Controller;

use ILIAS\DI\Container;
use ILIAS\HTTP\Wrapper\WrapperFactory;
use ILIAS\Plugin\Libraries\ControllerHandler\BaseController;
use ILIAS\Plugin\Libraries\ControllerHandler\ControllerHandler;
use ILIAS\Plugin\MatrixChat\Form\MailTemplateForm;
use ILIAS\Plugin\MatrixChat\Model\MailError;
use ILIAS\Plugin\MatrixChat\Model\MailTemplate;
use ILIAS\Plugin\MatrixChat\Repository\MailTemplatesRepository;
use ILIAS\Plugin\MatrixChat\Table\MailTemplatesTable;
use ILIAS\Plugin\MatrixChat\Utils\UiUtil;
use ILIAS\Refinery\Factory;
use ilLink;
use ilLogger;
use ilMail;
use ilMatrixChatConfigGUI;
use ilMatrixChatPlugin;
use ilObject;
use ilObjUser;
use ilTabsGUI;

class MailTemplatesController extends BaseController
{
    public const string CMD_SHOW_MAIL_TEMPLATES_CONFIG = "showSettings";
    public const string CMD_EDIT_MAIL_TEMPLATE = "editMailTemplate";
    public const string CMD_SAVE_MAIL_TEMPLATE = "saveMailTemplate";

    public const string TEMPLATE_NO_MATRIX_ACCOUNT = "noMatrixAccount";
    public const string TEMPLATE_MATRIX_ACCOUNT = "matrixAccount";

    public const array SUPPORTED_TEMPLATES = [
        self::TEMPLATE_NO_MATRIX_ACCOUNT,
        self::TEMPLATE_MATRIX_ACCOUNT
    ];

    private readonly MailTemplatesRepository $mail_template_repo;
    private readonly ilMatrixChatConfigGUI $config_gui;
    private readonly WrapperFactory $http_wrapper;
    private readonly Factory $refinery;
    private readonly ilMatrixChatPlugin $plugin;
    private readonly ilTabsGUI $tabs;
    private readonly ilLogger $logger;

    /** @var string[] */
    private readonly array $available_languages;
    private readonly UiUtil $ui_util;

    public function __construct(Container $dic, ControllerHandler $controller_handler)
    {
        parent::__construct($dic, $controller_handler);
        $this->config_gui = new ilMatrixChatConfigGUI();
        $this->http_wrapper = $dic->http()->wrapper();
        $this->refinery = $dic->refinery();
        $this->plugin = ilMatrixChatPlugin::getInstance();
        $this->tabs = $this->dic->tabs();
        $this->logger = $this->dic->logger()->root();
        $this->available_languages = $this->dic->language()->getInstalledLanguages();
        $this->mail_template_repo = new MailTemplatesRepository(
            $this->dic->database(),
            $this->dic->language(),
            $this->available_languages
        );
        $this->ui_util = new UiUtil($this->dic);
    }

    public function getTemplatePlaceholders(ilObjUser $user, ?int $obj_ref_id = null): array
    {
        return [
            "[FIRSTNAME]" => $user->getFirstname(),
            "[LASTNAME]" => $user->getLastname(),
            "[OBJECT_TITLE]" => $obj_ref_id
                ? ilObject::_lookupTitle(ilObject::_lookupObjId($obj_ref_id))
                : "",
            "[CHAT_SETTINGS_LINK]" => BaseUserConfigController::buildPermanentLink(),
            "[OBJECT_LINK]" => $obj_ref_id
                ? ilLink::_getStaticLink($obj_ref_id, ilObject::_lookupType($obj_ref_id, true))
                : "",
        ];
    }

    public function showSettings(): void
    {
        $this->injectTabs(ilMatrixChatConfigGUI::TAB_MAIL_TEMPLATES);

        $table = new MailTemplatesTable(
            $this->dic,
            $this,
            $this->mail_template_repo
        );

        $this->main_tpl->setContent($table->render());
    }

    public function editMailTemplate(?MailTemplateForm $form = null): void
    {
        $this->tabs->setBackTarget(
            $this->plugin->txt("config.mailTemplates.title"),
            $this->getCommandLink(self::CMD_SHOW_MAIL_TEMPLATES_CONFIG)
        );

        $language = $this->verifyQueryParameterExists("language");
        $template = $this->verifyQueryParameterExists("template");
        $this->checkLanguageId($language);
        $this->checkTemplateId($template);

        $mail_template = $this->mail_template_repo->read($template, $language);

        if (!$mail_template) {
            $this->ui_util->sendFailure(sprintf(
                $this->plugin->txt("config.mailTemplates.template.notFound"),
                $template,
                $language
            ));
            $this->redirectToCommand(self::CMD_SHOW_MAIL_TEMPLATES_CONFIG);
        }

        if (!$form) {
            $form = new MailTemplateForm($this, $language, $template);
            $form->setValuesByArray([
                "subject" => $mail_template->getSubject(),
                "content" => $mail_template->getContent(),
                "active" => $mail_template->isActive()
            ]);
        }

        $this->main_tpl->setContent($form->getHTML());
    }

    public function saveMailTemplate(): void
    {
        $language = $this->verifyQueryParameterExists("language");
        $template = $this->verifyQueryParameterExists("template");
        $this->checkLanguageId($language);
        $this->checkTemplateId($template);

        $form = new MailTemplateForm($this, $language, $template);

        if (!$form->checkInput()) {
            $form->setValuesByPost();
            $this->editMailTemplate($form);
            return;
        }

        $mail_template = new MailTemplate(
            $template,
            $language,
            $form->getInput("subject"),
            $form->getInput("content"),
            false,
            (bool) $form->getInput("active")
        );

        $this->mail_template_repo->save($mail_template);
        $this->ui_util->sendSuccess($this->plugin->txt("config.mailTemplates.template.saved.success"));
        $this->redirectToCommand(
            self::CMD_EDIT_MAIL_TEMPLATE,
            [
                "template" => $template,
                "language" => $language
            ]
        );
    }

    private function verifyQueryParameterExists(string $parameter_name): string
    {
        $parameter = $this->http_wrapper->query()->retrieve(
            $parameter_name,
            $this->refinery->byTrying([
                $this->refinery->kindlyTo()->string(),
                $this->refinery->always(null)
            ])
        );

        if ($parameter === null) {
            $this->ui_util->sendFailure(
                sprintf($this->plugin->txt("general.plugin.requiredParameterMissing"), $parameter_name)
            );
            $this->redirectToCommand(self::CMD_SHOW_MAIL_TEMPLATES_CONFIG);
        }

        return $parameter;
    }

    private function checkLanguageId(string $language_id, bool $redirect_on_error = true): bool
    {
        if (in_array($language_id, $this->available_languages, true)) {
            return true;
        }

        if ($redirect_on_error) {
            $this->ui_util->sendFailure(sprintf(
                $this->plugin->txt("config.mailTemplates.template.unsupported.language"),
                $language_id
            ));
            $this->redirectToCommand(self::CMD_SHOW_MAIL_TEMPLATES_CONFIG);
        }
        return false;
    }

    public function sendMail(int $obj_ref_id, ilObjUser $user, string $template, string $language): ?MailError
    {
        if (!$this->checkTemplateId($template, false)) {
            $this->logger->error(sprintf(
                "Unable to send mail template '%s' (language: '%s') to user with id '%s'. Template does not exist.",
                $template,
                $language,
                $user->getId()
            ));
            return new MailError(
                $user->getLogin(),
                sprintf(
                    $this->plugin->txt("config.mailTemplates.template.unsupported.template"),
                    $template
                ),
                $obj_ref_id,
                $template,
                $language
            );
        }

        if (!$this->checkLanguageId($language, false)) {
            $this->logger->error(sprintf(
                "Unable to send mail template '%s' (language: '%s') to user with id '%s'. Language not supported.",
                $template,
                $language,
                $user->getId()
            ));
            return new MailError(
                $user->getLogin(),
                sprintf(
                    $this->plugin->txt("config.mailTemplates.template.unsupported.language"),
                    $language
                ),
                $obj_ref_id,
                $template,
                $language
            );
        }

        $mail = new ilMail(ANONYMOUS_USER_ID);

        $mail_template = $this->mail_template_repo->read($template, $language);
        if (!$mail_template) {
            $this->logger->error(sprintf(
                "No template with the ID '%s' could be found for the language '%s'",
                $template,
                $language
            ));

            return new MailError(
                $user->getLogin(),
                sprintf(
                    $this->plugin->txt("config.mailTemplates.template.notFound"),
                    $template,
                    $language
                ),
                $obj_ref_id,
                $template,
                $language
            );
        }

        if (!$mail_template->isActive()) {
            return null;
        }

        $subject = $mail_template->getSubject();
        $content = $mail_template->getContent();

        foreach ($this->getTemplatePlaceholders($user, $obj_ref_id) as $placeholder => $value) {
            $subject = str_replace($placeholder, $value, $subject);
            $content = str_replace($placeholder, $value, $content);
        }

        $errors = $mail->enqueue(
            $user->getLogin(),
            "",
            "",
            $subject,
            $content,
            []
        );

        $mail_error = null;
        $error_messages = [];
        foreach ($errors as $error) {
            $error_messages[] = $error->getLanguageVariable();
            $this->logger->error(sprintf(
                "Error occurred trying to send mail to user with id '%s'. Error: %s | obj-ref-id: %s, template: %s, language: %s",
                $user->getId(),
                $error->getLanguageVariable(),
                $obj_ref_id,
                $template,
                $language
            ));
        }

        if ($error_messages !== []) {
            $mail_error = new MailError(
                $user->getLogin(),
                implode(", ", $error_messages),
                $obj_ref_id,
                $template,
                $language
            );
        }

        return $mail_error;
    }

    /** @param MailError[] $mail_errors */
    public function showMailErrors(array $mail_errors): void
    {
        if ($mail_errors !== []) {
            $mail_error_message = "<br><ul>";

            foreach ($mail_errors as $mail_error) {
                $mail_error_message .= "<li>" . $mail_error->formatMessage() . "</li>";
            }
            $mail_error_message .= "</ul>";

            $this->ui_util->sendFailure(sprintf(
                $this->plugin->txt("mail.send.failed"),
                $mail_error_message
            ));
        }
    }

    private function checkTemplateId(string $template_id, bool $redirect_on_error = true): bool
    {
        if (in_array($template_id, self::SUPPORTED_TEMPLATES, true)) {
            return true;
        }

        if ($redirect_on_error) {
            $this->ui_util->sendFailure(sprintf(
                $this->plugin->txt("config.mailTemplates.template.unsupported.template"),
                $template_id
            ));
            $this->redirectToCommand(self::CMD_SHOW_MAIL_TEMPLATES_CONFIG);
        }
        return false;
    }

    public function injectTabs(?string $tab_id = null): void
    {
        $this->config_gui->injectTabs($tab_id);
    }

    public function getCtrlClassesForCommand(string $cmd): array
    {
        return [ilMatrixChatConfigGUI::class];
    }
}
