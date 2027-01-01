<?php

declare(strict_types=1);

/**
 * File: src/Modules/Admin/Controllers/Api/AiApiController.php
 * Architectural Purpose: REST API endpoint exposing AI-assisted content generation features
 * (e.g. block/page summary generation) to the admin back-office.
 * Package: Zero\Modules\Admin\Controllers\Api
 */

namespace Zero\Modules\Admin\Controllers\Api;

use Zero\Core\App;
use Zero\Database\DB;
use Zero\Services\AiService;
use Zero\Support\Logger;

/**
 * Class AiApiController
 */
class AiApiController extends AdminApiControllerBase
{
    /**
     * Characters of content sent to the AI provider; anything longer is cut.
     */
    public const MAX_CONTENT_LENGTH = 20000;

    /**
     * AI summaries a site may request per hour. Per site, not per user: a site admin can create
     * more users, and each request is billed to the platform's own API key.
     */
    public const MAX_SUMMARIES_PER_HOUR = 30;

    /**
     * Handles the incoming HTTP action request context and dispatches response frames.
     *
     * @param mixed $matches Argument descriptor.
     * @return mixed Response output.
     */
    public function handle($matches)
    {
        $this->authenticate();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $uri = \parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        $body = $this->parseBody();

        if (\preg_match('#^/api/v1/admin/ai/generate-summary/?$#', $uri) && $method === 'POST') {
            $this->handleAiGenerateSummary($body);
        }

        $this->respond(['success' => false, 'error' => 'Endpoint not found or method not allowed'], 404);
    }

    /**
     * Handle ai generate summary processing implementation helper.
     *
     * @param mixed $body Argument descriptor.
     * @return mixed Response output.
     */
    protected function handleAiGenerateSummary($body)
    {
        $content = $body['content'] ?? '';
        if (!\is_string($content) || \trim($content) === '') {
            $this->respond([
                'success' => false,
                'error' => 'No block content provided to generate summary from.'
            ], 400);
        }

        $content = \mb_substr($content, 0, self::MAX_CONTENT_LENGTH);

        $recent = (int) DB::query(
            "SELECT COUNT(*) FROM audit_logs WHERE action = 'ai_summary_requested' AND site_id = ? AND created_at >= ?",
            [App::getCurrentSiteId(), \gmdate('Y-m-d H:i:s', \time() - 3600)]
        )->fetchColumn();
        if ($recent >= self::MAX_SUMMARIES_PER_HOUR) {
            $this->respond([
                'success' => false,
                'error' => 'This site has reached its hourly limit for AI summaries. Please try again later.'
            ], 429);
        }

        $prompt = "You are an expert copywriter. Generate a concise, engaging, single-paragraph summary (under 250 characters) summarizing the following content of a web page/blog post. Do not include any HTML tags, emojis, markdown, introductory phrases, or conversational filler. Output ONLY the raw paragraph text:\n\n" . $content;

        try {
            if (!AiService::isAvailable()) {
                throw new \Exception("AI Provider is not configured or available.");
            }
            Logger::log($_SESSION['user_id'] ?? null, 'ai_summary_requested', 'ai', null, ['length' => \mb_strlen($content)]);
            $summary = AiService::generate($prompt);
            $this->respond([
                'success' => true,
                'summary' => \trim($summary)
            ]);
        } catch (\Exception $e) {
            $this->respond([
                'success' => false,
                'error' => 'AI Generation Failed: ' . $e->getMessage()
            ], 500);
        }
    }
}
