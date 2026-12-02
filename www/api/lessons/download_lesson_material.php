<?php
declare(strict_types=1);
// GET /api/lessons/download_lesson_material.php — Download a lesson file.
// Method, scope, access and parameters: www/api/_lib/registry.php.
require_once __DIR__ . '/../_lib/api.php';

Api::run(__FILE__, function (UserContext $ctx, array $p): array|ApiFile {
    $resource = ApiViews::need(ResourceManagement::find($p['id']), 'Material');
    if (!$ctx->admin && !ResourceManagement::canUserDownload($ctx->id, $p['id'])) {
        throw new ForbiddenException('That material is not yours to download.');
    }
    if ($resource['resource_type'] !== 'file' || empty($resource['private_file_id'])) {
        throw new InvalidArgumentException('That material is a link, not a file: ' . (string)$resource['url']);
    }
    $file = ApiViews::need(Files::getPrivateFileForDownload((int)$resource['private_file_id']), 'File');
    return new ApiFile((string)$file['data'], (string)($file['content_type'] ?? ''), (string)($file['original_filename'] ?: 'material'));
});
