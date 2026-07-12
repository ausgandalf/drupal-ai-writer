<?php

namespace Drupal\ai_writer\Controller;

use Drupal\Component\Utility\Xss;
use Drupal\Core\Controller\ControllerBase;
use Drupal\ai_writer\Service\OpenAiClient;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Handles AJAX generation requests from node forms.
 */
class AiWriterController extends ControllerBase {

  /**
   * The OpenAI client service.
   *
   * @var \Drupal\ai_writer\Service\OpenAiClient
   */
  protected $openAiClient;

  /**
   * Constructs the controller.
   */
  public function __construct(OpenAiClient $openai_client) {
    $this->openAiClient = $openai_client;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('ai_writer.openai_client')
    );
  }

  /**
   * Generate content from a prompt and return sanitized HTML.
   */
  public function generate(Request $request) {
    $data = json_decode($request->getContent(), TRUE);
    $prompt = isset($data['prompt']) ? trim($data['prompt']) : '';

    if ($prompt === '') {
      return new JsonResponse(['error' => (string) $this->t('Please enter an instruction for the AI Writer.')], 400);
    }

    if (mb_strlen($prompt) > 4000) {
      return new JsonResponse(['error' => (string) $this->t('Your instruction is too long. Please keep it under 4000 characters.')], 400);
    }

    try {
      $html = $this->openAiClient->generate($prompt);
    }
    catch (\RuntimeException $e) {
      return new JsonResponse(['error' => $e->getMessage()], 502);
    }

    // Allow the standard set of formatting tags we asked the model to produce.
    $allowed = [
      'p', 'br', 'h2', 'h3', 'h4', 'ul', 'ol', 'li',
      'strong', 'em', 'b', 'i', 'a', 'blockquote',
    ];
    $safe_html = Xss::filter($html, $allowed);

    return new JsonResponse(['html' => $safe_html]);
  }

}
