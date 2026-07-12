<?php

namespace Drupal\ai_writer\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configure AI Writer settings (OpenAI API key and model).
 */
class AiWriterSettingsForm extends ConfigFormBase {

  const SETTINGS = 'ai_writer.settings';

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ai_writer_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return [self::SETTINGS];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config(self::SETTINGS);

    $key_description = $this->t('Your secret key from <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener">platform.openai.com</a>. Stored in configuration — treat exported config as sensitive. The <code>OPENAI_API_KEY</code> environment variable, if set, takes precedence over this value.');

    if (\Drupal::service('ai_writer.openai_client')->isKeyFromEnvironment()) {
      $form['env_notice'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--status']],
        'text' => [
          '#markup' => $this->t('The API key is currently being read from the <code>OPENAI_API_KEY</code> environment variable. Any key entered below is only used as a fallback when that variable is not set.'),
        ],
      ];
    }

    $form['api_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('OpenAI API key'),
      '#description' => $key_description,
      '#default_value' => $config->get('api_key'),
      '#maxlength' => 255,
      '#attributes' => ['autocomplete' => 'off'],
    ];

    $form['model'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Model'),
      '#description' => $this->t('The OpenAI chat model to use, e.g. <em>gpt-4o-mini</em>, <em>gpt-4o</em>, or <em>gpt-4.1-mini</em>.'),
      '#default_value' => $config->get('model') ?: 'gpt-4o-mini',
      '#required' => TRUE,
    ];

    $form['system_prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('System prompt'),
      '#description' => $this->t('Instructions that shape every generation. This is where the HTML formatting rules live.'),
      '#default_value' => $config->get('system_prompt'),
      '#rows' => 6,
    ];

    $form['advanced'] = [
      '#type' => 'details',
      '#title' => $this->t('Advanced'),
      '#open' => FALSE,
    ];

    $form['advanced']['max_tokens'] = [
      '#type' => 'number',
      '#title' => $this->t('Max output tokens'),
      '#default_value' => $config->get('max_tokens') ?: 1500,
      '#min' => 128,
      '#max' => 16000,
    ];

    $form['advanced']['temperature'] = [
      '#type' => 'number',
      '#title' => $this->t('Temperature'),
      '#description' => $this->t('0 = focused and deterministic, 1 = more creative.'),
      '#default_value' => $config->get('temperature') ?? 0.7,
      '#min' => 0,
      '#max' => 2,
      '#step' => 0.1,
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->config(self::SETTINGS)
      ->set('api_key', trim($form_state->getValue('api_key')))
      ->set('model', trim($form_state->getValue('model')))
      ->set('system_prompt', $form_state->getValue('system_prompt'))
      ->set('max_tokens', (int) $form_state->getValue('max_tokens'))
      ->set('temperature', (float) $form_state->getValue('temperature'))
      ->save();

    parent::submitForm($form, $form_state);
  }

}
