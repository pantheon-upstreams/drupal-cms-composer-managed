<?php

declare(strict_types=1);

namespace Drupal\drupal_cms_installer\Install\Tasks;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Extension\Install\TasksInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Language\Language;
use Drupal\Core\Language\LanguageDefault;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationManager;
use Drupal\drupal_cms_installer\FileTranslation;
use Drupal\drupal_cms_installer\Form\SiteNameForm;
use Drupal\drupal_cms_installer\Form\SiteSettingsForm;
use Drupal\drupal_cms_installer\Form\SiteTemplateForm;
use Drupal\drupal_cms_installer\SiteTemplate;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Defines and alters install tasks.
 *
 * @internal
 *   Everything in the Drupal CMS installer is internal and may be changed or
 *   removed at any time without warning. External code should not interact
 *   with this class.
 */
final class Tasks implements TasksInterface, ContainerInjectionInterface {

  use AutowireTrait;
  use StringTranslationTrait;

  public function __construct(
    private readonly FileSystemInterface $fileSystem,
    #[Autowire(param: 'site.path')] private readonly string $sitePath,
    private readonly StateInterface $state,
    private readonly LanguageDefault $defaultLanguage,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<mixed> $install_state
   *
   * @phpstan-return array<mixed>
   */
  public function getTasks(array &$install_state): array {
    return [];
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<mixed> $tasks
   * @phpstan-param array<mixed> $install_state
   */
  public function alter(array &$tasks, array $install_state): void {
    $translation = $this->getStringTranslation();
    assert($translation instanceof TranslationManager);

    // Add a translator that always loads this profile's translations from a
    // file. This avoids us needing to import the profile's translations, which
    // are useless after installation, into the database. Because translators
    // are tagged services, this works in all stages of the installer.
    $translation->addTranslator(
      new FileTranslation($this->sitePath . '/files/translations', $this->fileSystem),
    );

    $insert_before = function (string $key, array $additions) use (&$tasks): void {
      $key = array_search($key, array_keys($tasks), TRUE);
      if ($key === FALSE) {
        return;
      }
      // This isn't very clean, but it's the only way to positionally splice
      // into an associative (and therefore by definition unordered) array.
      $tasks_before = array_slice($tasks, 0, $key, TRUE);
      $tasks_after = array_slice($tasks, $key, NULL, TRUE);
      $tasks = $tasks_before + $additions + $tasks_after;
    };

    // Skip the standalone language selection step in favor of the language
    // switcher added to the early installer by the theme.
    // @see drupal_cms_installer_theme_preprocess_install_page()
    $tasks['install_select_language']['run'] = INSTALL_TASK_SKIP;

    // Install in English by default.
    global $install_state;
    $install_state['parameters']['langcode'] ??= 'en';

    // Once a site template has been chosen, the installer may have decided on a
    // different site default language than the one chosen at the start, because
    // the template ships its content in specific languages. Core derives the
    // site default language from the `langcode` parameter on every request, so
    // that decision has to be applied again on every request.
    // @see \Drupal\drupal_cms_installer\Form\SiteTemplateForm::submitForm()
    // @see install_begin_request()
    $template = $this->state->get(SiteTemplateForm::STATE_KEY);
    if ($template instanceof SiteTemplate && $template->userChosenLangcode) {
      $site_default_langcode = $template->getDefaultLangcode();

      // Install in the chosen language.
      $install_state['parameters']['langcode'] = $site_default_langcode;
      $this->defaultLanguage->set(
        new Language(['id' => $site_default_langcode]),
      );
      // Keep talking to the person in the language they chose, even if the site
      // is being set up in another one.
      $translation->setDefaultLangcode($template->userChosenLangcode);

      // Core deletes English at the end of a non-English install, unless the
      // profile asks to keep it. If the site template ships English content, we
      // definitely need to keep English around.
      // @see install_download_additional_translations_operations()
      $install_state['profile_info']['keep_english'] = $site_default_langcode !== 'en' && in_array('en', $template->availableLangcodes, TRUE);

      // When the user's chosen language and the template's default language
      // differ, the site needs both languages. That means Language and Locale
      // must be installed. Core normally installs Locale on its own when the
      // site default language is not English, but the template may have
      // changed the default to English, so we can't rely on core to do it.
      // @see install_profile_info()
      if ($template->userChosenLangcode !== $site_default_langcode) {
        $install_state['profile_info']['install'][] = 'language';
        $install_state['profile_info']['install'][] = 'locale';
      }
    }
    // Once the site template has been applied, add the chosen language if the
    // site was set up in another one. This runs before core imports
    // translations for every language on the site.
    $insert_before('install_import_translations', [
      'drupal_cms_installer_add_chosen_language' => [],
    ]);

    // We might need to download translations if not installing in English.
    $tasks['install_download_translation']['run'] = $install_state['parameters']['langcode'] === 'en'
      ? INSTALL_TASK_SKIP
      : INSTALL_TASK_RUN_IF_REACHED;
    // If translations will be downloaded, ensure that we also download the
    // translations for this profile.
    $tasks['install_download_translation']['function'] = 'drupal_cms_installer_download_translations';

    // We need to override the database settings form because form alter hooks
    // are not invoked in the early installer.
    $tasks['install_settings_form']['function'] = SiteSettingsForm::class;

    // When we install the profile itself, we'll also need User to configure the
    // site and administrator account.
    $install_profile_task = [
      'function' => 'drupal_cms_installer_install_profile',
    ] + $tasks['install_install_profile'];

    $configure_form_task = $tasks['install_configure_form'];
    unset($tasks['install_install_profile'], $tasks['install_configure_form']);

    // Setting the site name is the last step of the early installer, which is
    // when it's still safe to change the language.
    $insert_before('install_base_system', [
      SiteNameForm::class => [
        'display_name' => t('Name your site'),
        'type' => 'form',
        'run' => array_key_exists('name', $install_state['parameters'])
          ? INSTALL_TASK_SKIP
          : INSTALL_TASK_RUN_IF_REACHED,
        'function' => SiteNameForm::class,
      ],
    ]);

    // Before applying any recipes:
    // - Install the profile itself.
    // - Choose a name for the site.
    // - Choose a site template.
    // - Set up the administrator account.
    $insert_before('install_profile_modules', [
      'install_install_profile' => $install_profile_task,
      SiteTemplateForm::class => [
        'display_name' => t('Choose site template'),
        'type' => 'form',
        'run' => $install_state['parameters'][SiteTemplateForm::TASK_ID] ?? INSTALL_TASK_RUN_IF_REACHED,
        'function' => SiteTemplateForm::class,
      ],
      'install_configure_form' => $configure_form_task,
    ]);

    // Wrap the install_profile_modules() function, which returns a batch job,
    // and add all the necessary operations to apply the chosen template recipe.
    $tasks['install_profile_modules']['function'] = 'drupal_cms_installer_apply_recipes';

    // Replace locale's config langcode rewrite batch with
    // config_language_lock's.
    $tasks['install_finish_translations']['function'] = 'drupal_cms_installer_finish_translations';

    // `drupal_cms_installer_finished()` takes several seconds: it uninstalls
    // this profile, rebuilds the router, and flushes all caches. Nothing is
    // rendered while it runs, so without this the browser sits on the last
    // batch page, showing a progress bar that reached 100% seconds ago. Display
    // a page of our own first, which stays on screen for the duration.
    $insert_before('install_finished', [
      'drupal_cms_installer_almost_ready' => [
        'function' => 'drupal_cms_installer_almost_ready',
        'display_name' => t('Finishing up'),
        'type' => 'normal',
      ],
    ]);

    // When the installation is finished, perform additional cleanup tasks (i.e.
    // uninstall this profile).
    $tasks['install_finished']['function'] = 'drupal_cms_installer_finished';
  }

}
