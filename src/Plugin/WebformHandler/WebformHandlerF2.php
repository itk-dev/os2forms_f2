<?php

namespace Drupal\os2forms_f2\Plugin\WebformHandler;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\os2forms_f2\Exception\F2NonUniqueCaseException;
use Drupal\os2forms_f2\Exception\F2NonUniqueMatterException;
use Drupal\os2forms_f2\Helper\F2Helper;
use Drupal\os2forms_f2\Helper\WebformHelperF2;
use Drupal\os2forms_f2\Settings;
use Drupal\os2forms_f2\Settings\ArchiveSettings;
use Drupal\os2forms_f2\Settings\ArchiveSettings\ArchiveTarget;
use Drupal\os2forms_f2\Settings\ArchiveSettings\ArchiveTargetCase;
use Drupal\os2forms_f2\Settings\ArchiveSettings\ArchiveTargetMatter;
use Drupal\os2forms_f2\Settings\GeneralSettings;
use Drupal\webform\Plugin\WebformHandlerBase;
use Drupal\webform\Utility\WebformDialogHelper;
use Drupal\webform\WebformSubmissionInterface;
use ItkDev\F2ApiClient\Model\Document;
use ItkDev\F2ApiClient\Model\Matter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use ItkDev\F2ApiClient\Model\Matter\Type as MatterType;
use ItkDev\F2ApiClient\Model\Matter\Status as MatterStatus;
use ItkDev\F2ApiClient\Model\Matter\AccessLevel as MatterAccessLevel;

/**
 * F2 Webform Handler.
 *
 * @WebformHandler(
 *   id = "os2forms_f2_f2",
 *   label = @Translation("F2", context="os2forms_f2"),
 *   category = @Translation("Web services", context="os2forms_f2"),
 *   description = @Translation("Sends webform submission to F2.", context="os2forms_f2"),
 *   cardinality = \Drupal\webform\Plugin\WebformHandlerInterface::CARDINALITY_UNLIMITED,
 *   results = \Drupal\webform\Plugin\WebformHandlerInterface::RESULTS_IGNORED,
 *   submission = \Drupal\webform\Plugin\WebformHandlerInterface::SUBMISSION_REQUIRED,
 * )
 */
final class WebformHandlerF2 extends WebformHandlerBase {
  use StringTranslationTrait;
  use WebformHandlerAdditionalStatesTrait;

  /**
   * Webform handler ID.
   *
   * This ID should match the one assigned in the @WebformHandlerBase
   * incantation.
   */
  public const string ID = 'os2forms_f2_f2';

  /**
   * The settings.
   */
  protected Settings $settingsService;

  /**
   * The webform helper.
   */
  protected WebformHelperF2 $helper;

  /**
   * The F2 helper.
   */
  protected F2Helper $f2;

  /**
   * The request stack.
   */
  protected RequestStack $requestStack;

  /**
   * {@inheritdoc}
   */
  #[\Override]
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->settingsService = $container->get(Settings::class);
    $instance->helper = $container->get(WebformHelperF2::class);
    $instance->f2 = $container->get(F2Helper::class);
    /** @var RequestStack $requestStack */
    $requestStack = $container->get('request_stack');
    $instance->requestStack = $requestStack;

    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The default configuration.
   */
  #[\Override]
  public function defaultConfiguration() {
    return $this->additionalStatesDefaultConfiguration();
  }

  /**
   * {@inheritdoc}
   */
  #[\Override]
  public function getOffCanvasWidth(): string {
    return WebformDialogHelper::DIALOG_NONE;
  }

  /**
   * {@inheritdoc}
   */
  #[\Override]
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $generalSettings = $this->settingsService->getGeneralSettings();
    $settings = $this->settingsService->getArchiveSettings((array) ($this->getSetting(ArchiveSettings::NAME)));

    $archiveTargetOptions = [
      ArchiveTarget::Case->value => $this->t('Case', options: ['context' => 'os2forms_f2']),
      ArchiveTarget::Matter->value => $this->t('Matter', options: ['context' => 'os2forms_f2']),
    ];
    $enabledArchiveTargets = $generalSettings->getEnabledArchiveTargets();
    $archiveTargetOptions = array_filter(
      $archiveTargetOptions,
      static fn (string $target): bool => in_array($target, $enabledArchiveTargets),
      ARRAY_FILTER_USE_KEY
    );

    // We have to wrap all handler setting fields in a container to show them on
    // the "General" page only.
    $form[self::ID] = [
      '#type' => 'fieldset',
      '#title' => $this->t('F2 archive settings', options: ['context' => 'os2forms_f2']),
      '#description' => $this->t('Configuration for archiving in F2. See <a href=":user_manual_url">the user manual</a> for details.', [
        ':user_manual_url' => GeneralSettings::getFormBuilderUserManualUrl(),
      ], options: ['context' => 'os2forms_f2']),
      '#description_display' => 'before',

      ArchiveSettings::NAME => [
        ArchiveSettings::ATTACHMENT_ELEMENT => [
          '#type' => 'select',
          '#required' => TRUE,
          '#title' => $this->t('Attachment element', options: ['context' => 'os2forms_f2']),
          '#description' => $this->t('The element with the content for the main document in F2.', options: ['context' => 'os2forms_f2']),
          '#default_value' => $settings->attachmentElement,
          '#options' => $this->getAttachmentElements(),
        ],

        ArchiveSettings::DOCUMENT_TITLE => [
          '#type' => 'textfield',
          '#required' => TRUE,
          '#title' => $this->t('Document title', options: ['context' => 'os2forms_f2']),
          '#description' => $this->t(<<<'DESCRIPTION'
Title used for the attachment document. Tokens can be used in the title, and in addition the regular webform submission token (e.g. <code>[webform_submission:label]</code>) this token can be used:
<ul>
<li><code>[attachment:title]</code> the title of the selected attachment element</li>
</ul>
Max allowed length (after token expansion): @title_max_length.
DESCRIPTION, [
            '@title_max_length' => Document::TITLE_MAX_LENGTH,
          ], options: ['context' => 'os2forms_f2']),
          '#default_value' => $settings->documentTitle ?? $generalSettings->documentTitleDefaultValue ?? NULL,
        ],

        ArchiveSettings::ARCHIVE_FILES => [
          '#type' => 'checkbox',
          '#title' => $this->t('Archive files', options: ['context' => 'os2forms_f2']),
          '#description' => $this->t('If checked, any files on a submission will be archived in F2.', options: ['context' => 'os2forms_f2']),
          '#default_value' => $settings->archiveFiles,
        ],

        ArchiveSettings::FILE_DOCUMENT_TITLE => [
          '#type' => 'textfield',
          '#title' => $this->t('File document title', options: ['context' => 'os2forms_f2']),
          '#description' => $this->t(<<<'DESCRIPTION'
Title used for file documents. Tokens can be used in the title, and in addition the regular webform submission token (e.g. <code>[webform_submission:label]</code>) these tokens can be used:
<ul>
<li><code>[file:name]</code> the name of the file without any extension, e.g. <code>my-document</code></li>
<li><code>[file:element:title]</code> the title of the file element</li>
</ul>
Max allowed length (after token expansion): @title_max_length.
DESCRIPTION, [
            '@title_max_length' => Document::TITLE_MAX_LENGTH,
          ], options: ['context' => 'os2forms_f2']),
          '#default_value' => $settings->fileDocumentTitle ?: $generalSettings->matterFileDocumentTitleDefaultValue,

          '#states' => [
            'visible' => [
              ':input[name="settings[' . implode('][', [
                self::ID,
                ArchiveSettings::NAME,
                ArchiveSettings::ARCHIVE_FILES,
              ]) . ']"]' => [
                'checked' => TRUE,
              ],
            ],
            'required' => [
              ':input[name="settings[' . implode('][', [
                self::ID,
                ArchiveSettings::NAME,
                ArchiveSettings::ARCHIVE_FILES,
              ]) . ']"]' => [
                'checked' => TRUE,
              ],
            ],
          ],
        ],

        ArchiveSettings::ARCHIVE_TARGET => [
          '#type' => 'select',
          '#required' => TRUE,
          '#title' => $this->t('Archive target', options: ['context' => 'os2forms_f2']),
          '#default_value' => $settings->archiveTarget?->value,
          '#options' => $archiveTargetOptions,
        ],

        ArchiveTargetCase::NAME => [
          '#type' => 'fieldset',
          '#title' => $this->t('Case', options: ['context' => 'os2forms_f2']),
          '#states' => [
            'visible' => [
              ':input[name="settings[' . implode('][', [
                self::ID,
                ArchiveSettings::NAME,
                ArchiveSettings::ARCHIVE_TARGET,
              ]) . ']"]' => [
                'value' => ArchiveTarget::Case->value,
              ],
            ],
          ],

          ArchiveTargetCase::CASE_IDENTIFIER => [
            '#type' => 'textfield',
            '#title' => $this->t('Case identifier', options: ['context' => 'os2forms_f2']),
            '#description' => $this->t('Case number or search terms that uniquely identify a single case.', options: ['context' => 'os2forms_f2']),
            '#default_value' => $settings->archiveTargetCase?->caseIdentifier,

            '#states' => [
              'required' => [
                ':input[name="settings[' . implode('][', [
                  self::ID,
                  ArchiveSettings::NAME,
                  ArchiveSettings::ARCHIVE_TARGET,
                ]) . ']"]' => [
                  'value' => ArchiveTarget::Case->value,
                ],
              ],
            ],
          ],

          ArchiveTargetCase::MATTER_TITLE => [
            '#type' => 'textfield',
            '#title' => $this->t('Matter title', options: ['context' => 'os2forms_f2']),
            '#description' => $this->t('The title of the matter that will be created for the document. Tokens can be used in the title, e.g. <code>[webform_submission:label]</code>. Max allowed length (after token expansion): @title_max_length.', [
              '@title_max_length' => Matter::TITLE_MAX_LENGTH,
            ], options: ['context' => 'os2forms_f2']),
            '#default_value' => $settings->archiveTargetCase->matterTitle ?? $generalSettings->archiveTargetCase->matterTitleDefaultValue ?? NULL,

            '#states' => [
              'required' => [
                ':input[name="settings[' . implode('][', [
                  self::ID,
                  ArchiveSettings::NAME,
                  ArchiveSettings::ARCHIVE_TARGET,
                ]) . ']"]' => [
                  'value' => ArchiveTarget::Case->value,
                ],
              ],
            ],
          ],

          ArchiveTargetCase::MATTER_TYPE => [
            '#type' => 'select',
            '#options' => [
              MatterType::Inbound->value => $this->t('Inbound', options: ['context' => 'os2forms_f2']),
              MatterType::Internal->value => $this->t('Internal', options: ['context' => 'os2forms_f2']),
              MatterType::Outbound->value => $this->t('Outbound', options: ['context' => 'os2forms_f2']),
            ],
            '#title' => $this->t('Matter type', options: ['context' => 'os2forms_f2']),
            '#description' => $this->t('The type of the matter that will be created for the document.', options: ['context' => 'os2forms_f2']),
            '#default_value' => ($settings->archiveTargetCase->matterType ?? $generalSettings->archiveTargetCase->matterTypeDefaultValue ?? MatterType::Internal)->value,

            '#states' => [
              'required' => [
                ':input[name="settings[' . implode('][', [
                  self::ID,
                  ArchiveSettings::NAME,
                  ArchiveSettings::ARCHIVE_TARGET,
                ]) . ']"]' => [
                  'value' => ArchiveTarget::Case->value,
                ],
              ],
            ],
          ],

          ArchiveTargetCase::MATTER_STATUS => [
            '#type' => 'select',
            '#options' => [
              MatterStatus::InProgress->value => $this->t('In progress', options: ['context' => 'os2forms_f2']),
              MatterStatus::Closed->value => $this->t('Closed', options: ['context' => 'os2forms_f2']),
            ],
            '#title' => $this->t('Matter status', options: ['context' => 'os2forms_f2']),
            '#description' => $this->t('The status of the matter that will be created for the document.', options: ['context' => 'os2forms_f2']),
            '#default_value' => ($settings->archiveTargetCase->matterStatus ?? $generalSettings->archiveTargetCase->matterStatusDefaultValue ?? MatterStatus::Closed)->value,

            '#states' => [
              'required' => [
                ':input[name="settings[' . implode('][', [
                  self::ID,
                  ArchiveSettings::NAME,
                  ArchiveSettings::ARCHIVE_TARGET,
                ]) . ']"]' => [
                  'value' => ArchiveTarget::Case->value,
                ],
              ],
            ],
          ],

          ArchiveTargetCase::MATTER_ARCHIVED => [
            '#type' => 'checkbox',
            '#title' => $this->t('Archive matter', options: ['context' => 'os2forms_f2']),
            '#description' => $this->t('If set, the created matter will be archived.', options: ['context' => 'os2forms_f2']),
            '#default_value' => $settings->archiveTargetCase->matterArchived ?? $generalSettings->archiveTargetCase->matterArchivedDefaultValue ?? TRUE,
          ],

          ArchiveTargetCase::MATTER_ACCESS_LEVEL => [
            '#type' => 'select',
            '#options' => [
              MatterAccessLevel::Involved->value => $this->t('Involved', options: ['context' => 'os2forms_f2']),
              MatterAccessLevel::Unit->value => $this->t('Unit', options: ['context' => 'os2forms_f2']),
              MatterAccessLevel::All->value => $this->t('All', options: ['context' => 'os2forms_f2']),
            ],
            '#title' => $this->t('Matter access level', options: ['context' => 'os2forms_f2']),
            '#description' => $this->t('The access level of the matter that will be created for the document.', options: ['context' => 'os2forms_f2']),
            '#default_value' => ($settings->archiveTargetCase->matterAccessLevel ?? $generalSettings->archiveTargetCase->matterAccessLevelDefaultValue ?? MatterAccessLevel::All)->value,

            '#states' => [
              'required' => [
                ':input[name="settings[' . implode('][', [
                  self::ID,
                  ArchiveSettings::NAME,
                  ArchiveSettings::ARCHIVE_TARGET,
                ]) . ']"]' => [
                  'value' => ArchiveTarget::Case->value,
                ],
              ],
            ],
          ],

          ArchiveTargetCase::MATTER_RESPONSIBLE_PARTY_IDENTIFIER => [
            '#type' => 'textfield',
            '#title' => $this->t('Responsible party', options: ['context' => 'os2forms_f2']),
            '#required' => FALSE,
            '#description' => $this->t('The party responsible for the matter that will be created. Can be an email or a login which uniquely identifies a party', options: ['context' => 'os2forms_f2']),
            '#default_value' => $settings->archiveTargetCase->matterResponsiblePartyIdentifier ?? $generalSettings->archiveTargetCase->matterResponsiblePartyIdentifierDefaultValue ?? NULL,

            // This element's label indicates that the element is required, but
            // it is not. Therefore, we use a hack to show the element as being
            // not required!
            '#states' => [
              'required' => [
                ':input[name="settings[' . implode('][', [
                  self::ID,
                  ArchiveSettings::NAME,
                  ArchiveSettings::ARCHIVE_TARGET,
                ]) . ']"]' => [
                  'value' => 'this-is-a-hack',
                ],
              ],
            ],
          ],
        ],

        ArchiveTargetMatter::NAME => [
          '#type' => 'fieldset',
          '#title' => $this->t('Matter', options: ['context' => 'os2forms_f2']),
          '#states' => [
            'visible' => [
              ':input[name="settings[' . implode('][', [
                self::ID,
                ArchiveSettings::NAME,
                ArchiveSettings::ARCHIVE_TARGET,
              ]) . ']"]' => [
                'value' => ArchiveTarget::Matter->value,
              ],
            ],
          ],

          ArchiveTargetMatter::MATTER_IDENTIFIER => [
            '#type' => 'textfield',
            '#title' => $this->t('Matter identifier', options: ['context' => 'os2forms_f2']),
            '#description' => $this->t('Matter number or search terms that uniquely identify a single matter.', options: ['context' => 'os2forms_f2']),
            '#default_value' => $settings->archiveTargetMatter?->matterIdentifier,

            '#states' => [
              'required' => [
                ':input[name="settings[' . implode('][', [
                  self::ID,
                  ArchiveSettings::NAME,
                  ArchiveSettings::ARCHIVE_TARGET,
                ]) . ']"]' => [
                  'value' => ArchiveTarget::Matter->value,
                ],
              ],
            ],
          ],
        ],
      ],
    ];

    // Hide archive target selector when only a single options is enabled.
    if (1 === count($archiveTargetOptions)) {
      $element = &$form[self::ID][ArchiveSettings::NAME][ArchiveSettings::ARCHIVE_TARGET];
      $element['#type'] = 'hidden';
      $element['#default_value'] = array_key_first($archiveTargetOptions);
    }

    // Hide elements and set default values if overriding is not allowed.
    if (!($generalSettings->archiveTargetCase->matterTypeAllowOverride ?? TRUE)) {
      $element = &$form[self::ID][ArchiveSettings::NAME][ArchiveTargetCase::NAME][ArchiveTargetCase::MATTER_TYPE];
      $element['#type'] = 'hidden';
      $element['#default_value'] = $generalSettings->archiveTargetCase->matterTypeDefaultValue->value;
    }
    if (!($generalSettings->archiveTargetCase->matterStatusAllowOverride ?? TRUE)) {
      $element = &$form[self::ID][ArchiveSettings::NAME][ArchiveTargetCase::NAME][ArchiveTargetCase::MATTER_STATUS];
      $element['#type'] = 'hidden';
      $element['#default_value'] = $generalSettings->archiveTargetCase->matterStatusDefaultValue->value;
    }
    if (!($generalSettings->archiveTargetCase->matterAccessLevelAllowOverride ?? TRUE)) {
      $element = &$form[self::ID][ArchiveSettings::NAME][ArchiveTargetCase::NAME][ArchiveTargetCase::MATTER_ACCESS_LEVEL];
      $element['#type'] = 'hidden';
      $element['#default_value'] = $generalSettings->archiveTargetCase->matterAccessLevelDefaultValue->value;
    }
    if (!($generalSettings->archiveTargetCase->matterArchivedAllowOverride ?? TRUE)) {
      $element = &$form[self::ID][ArchiveSettings::NAME][ArchiveTargetCase::NAME][ArchiveTargetCase::MATTER_ARCHIVED];
      $element['#type'] = 'hidden';
      $element['#default_value'] = $generalSettings->archiveTargetCase->matterArchivedDefaultValue ? '1' : '0';
    }
    if (!($generalSettings->archiveTargetCase->matterResponsiblePartyIdentifierAllowOverride ?? TRUE)) {
      $element = &$form[self::ID][ArchiveSettings::NAME][ArchiveTargetCase::NAME][ArchiveTargetCase::MATTER_RESPONSIBLE_PARTY_IDENTIFIER];
      $element['#type'] = 'hidden';
      $element['#default_value'] = $generalSettings->archiveTargetCase->matterResponsiblePartyIdentifierDefaultValue ?? NULL;
    }

    // Show some details in the archive target.
    if (Request::METHOD_GET === $this->requestStack->getMainRequest()->getRealMethod()) {
      switch ($settings->archiveTarget) {
        case ArchiveTarget::Case:
          $caseIdentifier = $settings->archiveTargetCase?->caseIdentifier;
          if (NULL !== $caseIdentifier) {
            try {
              $case = $this->f2->fetchCaseByIdentifier($caseIdentifier);

              $details = [
                '#markup' => (string) $case,
              ];
            }
            catch (\Throwable $t) {
              $details = [
                '#markup' => $this->t('Error: @error', ['@error' => $t->getMessage()], options: ['context' => 'os2forms_f2']),
              ];
            }

            $form[self::ID][ArchiveSettings::NAME][ArchiveTargetCase::NAME]['details'] = [
              '#type' => 'details',
              '#attributes' => ['id' => 'archive-details'],
              '#open' => TRUE,
              '#title' => $this->t('Case details', options: ['context' => 'os2forms_f2']),
            ] + $details;
          }
          break;

        case ArchiveTarget::Matter:
          $matterIdentifier = $settings->archiveTargetMatter?->matterIdentifier;
          if (NULL !== $matterIdentifier) {
            try {
              $matter = $this->f2->fetchMatterByIdentifier($matterIdentifier);
              $details = [
                '#markup' => (string) $matter,
              ];
            }
            catch (\Throwable $t) {
              $details = [
                '#markup' => $this->t('Error: @error', ['@error' => $t->getMessage()], options: ['context' => 'os2forms_f2']),
              ];
            }

            $form[self::ID][ArchiveSettings::NAME][ArchiveTargetMatter::NAME]['details'] = [
              '#type' => 'details',
              '#attributes' => ['id' => 'archive-details'],
              '#open' => TRUE,
              '#title' => $this->t('Matter details', options: ['context' => 'os2forms_f2']),
            ] + $details;
          }
          break;

      }
    }

    $this->additionalStatesBuildConfigurationForm($form, $form_state);

    return $this->setSettingsParents($form);
  }

  /**
   * {@inheritdoc}
   */
  #[\Override]
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    parent::validateConfigurationForm($form, $form_state);

    $setError = static fn(string|array $path, TranslatableMarkup $message) => $form_state->setErrorByName(implode('][', (array) $path), $message);

    $targetKey = [self::ID, ArchiveSettings::NAME, ArchiveSettings::ARCHIVE_TARGET];
    $target = $form_state->getValue($targetKey);
    try {
      $target = ArchiveTarget::from($target);
      switch ($target) {
        case ArchiveTarget::Case:
          $key = [self::ID, ArchiveSettings::NAME, ArchiveTargetCase::NAME, ArchiveTargetCase::CASE_IDENTIFIER];
          $caseIdentifier = trim((string) $form_state->getValue($key));
          if ('' === $caseIdentifier) {
            $setError($key, t('Missing case identifier.', options: ['context' => 'os2forms_f2']));
          }
          else {
            try {
              $this->f2->fetchCaseByIdentifier($caseIdentifier);
            }
            catch (F2NonUniqueCaseException) {
              $setError($key, t('Identifier "@case_identifier" does not uniquely identify a case.', [
                '@case_identifier' => $caseIdentifier,
              ], options: ['context' => 'os2forms_f2']));
            }
            catch (\Throwable $throwable) {
              $setError($key, t('Cannot get case by identifier "@case_identifier" (@message).', [
                '@case_identifier' => $caseIdentifier,
                '@message' => $throwable->getMessage(),
              ], options: ['context' => 'os2forms_f2']));
            }
          }

          break;

        case ArchiveTarget::Matter:
          $key = [self::ID, ArchiveSettings::NAME, ArchiveTargetMatter::NAME, ArchiveTargetMatter::MATTER_IDENTIFIER];
          $matterIdentifier = trim((string) $form_state->getValue($key));
          if ('' === $matterIdentifier) {
            $setError($key, t('Missing matter identifier.', options: ['context' => 'os2forms_f2']));
          }
          else {
            try {
              $this->f2->fetchMatterByIdentifier($matterIdentifier);
            }
            catch (F2NonUniqueMatterException) {
              $setError($key, t('Identifier "@matter_identifier" does not uniquely identify a matter.', [
                '@matter_identifier' => $matterIdentifier,
              ], options: ['context' => 'os2forms_f2']));
            }
            catch (\Throwable $throwable) {
              $setError($key, t('Cannot get matter by identifier "@matter_identifier" (@message).', [
                '@matter_identifier' => $matterIdentifier,
                '@message' => $throwable->getMessage(),
              ], options: ['context' => 'os2forms_f2']));
            }
          }
          break;
      }
    }
    catch (\ValueError) {
      $setError($targetKey, $this->t('Invalid archive target: @target', ['@target' => $target], options: ['context' => 'os2forms_f2']));
    }
  }

  /**
   * {@inheritdoc}
   */
  #[\Override]
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    parent::submitConfigurationForm($form, $form_state);
    foreach ([
      ArchiveSettings::NAME,
    ] as $name) {
      $this->configuration[$name] = $form_state->getValue([self::ID, $name]);
    }

    $this->additionalStatesSubmitConfigurationForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  #[\Override]
  public function postSave(WebformSubmissionInterface $webform_submission, $update = TRUE): void {
    if (!$this->additionalStatesRunOnPostSave($webform_submission)) {
      return;
    }

    $this->helper->createJob($webform_submission, $this);
  }

  /**
   * {@inheritdoc}
   */
  #[\Override]
  public function getSummary(): array {
    $settings = $this->settingsService->getHandlerSettings($this);

    $summary = [];

    switch ($settings->archive?->archiveTarget) {
      case ArchiveTarget::Case:
        $caseIdentifier = $settings->archive->archiveTargetCase?->caseIdentifier;
        if ($caseIdentifier) {
          $summary[ArchiveTargetCase::NAME] = [
            '#markup' => $this->t('Archive on case "@case_identifier".', ['@case_identifier' => $caseIdentifier], options: ['context' => 'os2forms_f2']),
          ];
        }
        break;

      case ArchiveTarget::Matter:
        $matterIdentifier = $settings->archive->archiveTargetMatter?->matterIdentifier;
        if ($matterIdentifier) {
          $summary[ArchiveTargetMatter::NAME] = [
            '#markup' => $this->t('Archive on matter "@matter_identifier".', ['@matter_identifier' => $matterIdentifier], options: ['context' => 'os2forms_f2']),
          ];
        }
        break;
    }

    $build = [];
    if ($summary) {
      $build['summary'] = [
        '#type' => 'container',
      ] + $summary;
      $build['see_details'] = [
        '#type' => 'container',
        '#markup' => ' ' . $this->t('<a href=":edit_url">Edit</a> to see details.', [
          ':edit_url' => Url::fromRoute('entity.webform.handler.edit_form', [
            'webform' => $this->getWebform()->id(),
            'webform_handler' => $this->getHandlerId(),
          ])->toString(TRUE)->getGeneratedUrl(),
        ], options: ['context' => 'os2forms_f2']),
        '#weight' => 999,
      ];
    }

    return $build;
  }

  /**
   * Get attachment elements.
   *
   * @return array<string, mixed>
   *   The attachment elements.
   */
  private function getAttachmentElements(): array {
    $elements = $this->getWebform()->getElementsDecodedAndFlattened();

    $elementTypes = [
      'os2forms_attachment',
    ];
    $elements = array_filter(
      $elements,
      static fn(array $element) => in_array($element['#type'], $elementTypes, TRUE)
    );

    return array_map(static fn(array $element) => $element['#title'], $elements);
  }

}
