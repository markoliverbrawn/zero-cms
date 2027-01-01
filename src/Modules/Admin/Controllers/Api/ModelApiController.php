<?php

declare(strict_types=1);

/**
 * File: src/Modules/Admin/Controllers/Api/ModelApiController.php
 * Architectural Purpose: Generic REST API endpoint for any registered model (create/edit/delete/
 * reorder/cascade-check), driven entirely by App's model registry (App::getModelClass()) so it
 * works for every model without per-model controllers.
 * Package: Zero\Modules\Admin\Controllers\Api
 */

namespace Zero\Modules\Admin\Controllers\Api;

use Zero\Core\App;
use Zero\Database\DB;
use Zero\Models\Traits\IsOrderable;
use Zero\Support\Logger;
use Zero\Support\Security;

/**
 * Class ModelApiController
 */
class ModelApiController extends AdminApiControllerBase
{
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

        // Route: /api/v1/admin/models/([a-zA-Z0-9_-]+)/?$ (POST/create)
        if (\preg_match('#^/api/v1/admin/models/([a-zA-Z0-9_-]+)/?$#', $uri, $routeMatches)) {
            $modelName = $routeMatches[1];
            if ($method === 'POST') {
                $this->handleSaveModel($modelName, null, $body);
            }
        }

        // Route: /api/v1/admin/models/([a-zA-Z0-9_-]+)/reorder (POST)
        if (\preg_match('#^/api/v1/admin/models/([a-zA-Z0-9_-]+)/reorder/?$#', $uri, $routeMatches)) {
            $modelName = $routeMatches[1];
            if ($method === 'POST') {
                $this->handleReorderModel($modelName, $body);
            }
        }

        // Route: /api/v1/admin/models/([a-zA-Z0-9_-]+)/([a-zA-Z0-9\-]+)/cascade-check (GET)
        if (\preg_match('#^/api/v1/admin/models/([a-zA-Z0-9_-]+)/([a-zA-Z0-9\-]+)/cascade-check$#', $uri, $routeMatches)) {
            $modelName = $routeMatches[1];
            $id = $routeMatches[2];
            if ($method === 'GET') {
                $this->handleCascadeCheck($modelName, $id);
            }
        }

        // Route: /api/v1/admin/models/([a-zA-Z0-9_-]+)/([a-zA-Z0-9\-]+) (PATCH/edit or DELETE/delete)
        if (\preg_match('#^/api/v1/admin/models/([a-zA-Z0-9_-]+)/([a-zA-Z0-9\-]+)$#', $uri, $routeMatches)) {
            $modelName = $routeMatches[1];
            $id = $routeMatches[2];

            if ($method === 'DELETE') {
                $this->handleDeleteModel($modelName, $id);
            } elseif ($method === 'PATCH' || $method === 'POST') {
                $this->handleSaveModel($modelName, $id, $body);
            }
        }

        $this->respond(['success' => false, 'error' => 'Endpoint not found or method not allowed'], 404);
    }

    /**
     * Eager on-demand calculation of cascading deletes impact details for a target record ID.
     */
    protected function handleCascadeCheck($modelName, $id)
    {
        $model = App::getModelClass($modelName);
        if (!$model) {
            $this->respond(['success' => false, 'error' => 'Invalid model Name'], 400);
        }

        // Same permission as the delete this previews.
        App::requirePermission(App::permissionForModel($modelName) ?? 'content.edit');

        $record = $model::findInCurrentSite($id);
        if (!$record && \method_exists($model, 'findTrashed')) {
            $record = $model::findInCurrentSite($id, true);
        }
        if (!$record) {
            $this->respond(['success' => false, 'error' => 'Record not found'], 404);
        }

        // Check if model uses CascadesDeletes trait or has getCascadeDeletes method
        $cascadeModels = [];
        if (\method_exists($record, 'getCascadeDeletes')) {
            $cascadeModels = $record->getCascadeDeletes();
        } elseif (\property_exists($model, 'cascadeDeletes')) {
            try {
                $reflector = new \ReflectionClass($model);
                if ($reflector->hasProperty('cascadeDeletes')) {
                    $prop = $reflector->getProperty('cascadeDeletes');
                    $prop->setAccessible(true);
                    $cascadeModels = $prop->getValue();
                }
            } catch (\Exception $e) {
                // Fail-safe fallback
            }
        }

        $labels = [];
        if (!empty($cascadeModels)) {
            foreach ($cascadeModels as $childClass => $foreignKey) {
                if (\class_exists($childClass)) {
                    try {
                        $reflector = new \ReflectionClass($childClass);
                        $prop = $reflector->getProperty('tableName');
                        $prop->setAccessible(true);
                        $tableName = $prop->getValue();

                        // Defense-in-depth: $tableName/$foreignKey come from hardcoded
                        // $cascadeDeletes class metadata, never from request input, but table/
                        // column identifiers can't be bound via PDO placeholders -- so validate
                        // both are plain SQL identifiers AND that they match the live schema's
                        // actual table/column allow-list before interpolating them.
                        if (
                            !Security::isSafeSqlIdentifier($tableName) || !Security::isSafeSqlIdentifier($foreignKey)
                            || !Security::isKnownSqlTable($tableName) || !Security::isKnownSqlColumn($tableName, $foreignKey)
                        ) {
                            continue;
                        }

                        // Count matching child records that are not soft-deleted
                        $count = (int)DB::query("
                            SELECT COUNT(*) FROM {$tableName}
                            WHERE {$foreignKey} = ? AND deleted_at IS NULL
                        ", [$id])->fetchColumn();

                        if ($count > 0) {
                            $shortName = $reflector->getShortName();
                            $labels[] = "• " . $count . " " . ($count === 1 ? $shortName : $shortName . "s");
                        }
                    } catch (\Exception $e) {
                        // Safe fallback
                    }
                }
            }
        }

        $details = '';
        if (!empty($labels)) {
            $details = "Soft deleting this record will automatically cascade into:\n" . \implode("\n", $labels);
        }

        $this->respond([
            'success' => true,
            'details' => $details,
            'has_cascade' => !empty($labels)
        ]);
    }

    /**
     * Handle delete model processing implementation helper.
     *
     * @param mixed $modelName Argument descriptor.
     * @param mixed $id Argument descriptor.
     * @return mixed Response output.
     */
    protected function handleDeleteModel($modelName, $id)
    {
        $model = App::getModelClass($modelName);

        if (!$model) {
            $this->respond(['success' => false, 'error' => 'Invalid model name'], 400);
        }

        // Enforce Role-Based Access Control (RBAC) protection for sensitive tables or force-deletes
        $isForce = isset($_GET['force']) && $_GET['force'] === 'true';
        // Models without a dedicated permission are content: require content.edit.
        App::requirePermission(App::permissionForModel($modelName) ?? 'content.edit');
        if ($isForce) {
            App::requirePermission('content.destructive');
        }

        $record = $model::findInCurrentSite($id, $isForce);
        if ($record) {
            try {
                if ($isForce) {
                    $record->forceDelete();
                    Logger::log($_SESSION['user_id'] ?? null, 'force_delete', $modelName, $id, [
                        'title' => $record->title ?? ($record->filename ?? ($record->username ?? ''))
                    ]);
                } else {
                    $record->delete();
                    Logger::log($_SESSION['user_id'] ?? null, 'delete', $modelName, $id, [
                        'title' => $record->title ?? ($record->filename ?? ($record->username ?? ''))
                    ]);
                }
                $this->respond(['success' => true]);
            } catch (\PDOException $e) {
                // Database errors carry SQL and schema details, so they go to the log only. Other
                // exceptions are the models' own messages (e.g. "cannot delete the homepage").
                \error_log("ModelApiController: deleting {$modelName} {$id} failed: " . $e->getMessage());
                $this->respond(['success' => false, 'error' => 'Could not delete this record. Please try again later.'], 500);
            } catch (\Exception $e) {
                $this->respond(['success' => false, 'error' => $e->getMessage()], 500);
            }
        }

        $this->respond(['success' => false, 'error' => 'Record not found or already deleted'], 404);
    }

    /**
     * Handle reorder model processing implementation helper.
     *
     * @param mixed $modelName Argument descriptor.
     * @param mixed $body Argument descriptor.
     * @return mixed Response output.
     */
    protected function handleReorderModel($modelName, $body)
    {
        $model = App::getModelClass($modelName);

        if (!$model) {
            $this->respond(['success' => false, 'error' => 'Invalid model name'], 400);
        }

        // Enforce Role-Based Access Control (RBAC) protection for sensitive tables
        // Models without a dedicated permission are content: require content.edit.
        App::requirePermission(App::permissionForModel($modelName) ?? 'content.edit');

        // Check if model has IsOrderable trait or supports reordering
        $traits = \class_uses($model);
        $isOrderable = isset($traits[IsOrderable::class]) || (\method_exists($model, 'isOrderable') && $model::isOrderable());

        if (!$isOrderable) {
            $this->respond(['success' => false, 'error' => 'Model is not orderable'], 400);
        }

        $ids = $body['ids'] ?? [];
        if (!\is_array($ids)) {
            $this->respond(['success' => false, 'error' => 'Invalid or missing ids array'], 400);
        }

        // Perform reordering!
        $model::reorder($ids);

        Logger::log($_SESSION['user_id'] ?? null, 'update', $modelName, null, [
            'title' => 'Reordered list of ' . $modelName
        ]);

        $this->respond(['success' => true]);
    }

    /**
     * Handle save model processing implementation helper.
     *
     * @param mixed $modelName Argument descriptor.
     * @param mixed $id Argument descriptor.
     * @param mixed $body Argument descriptor.
     * @return mixed Response output.
     */
    protected function handleSaveModel($modelName, $id, $body)
    {
        $model = App::getModelClass($modelName);

        if (!$model) {
            $this->respond(['success' => false, 'error' => 'Invalid model name'], 400);
        }

        // Enforce Role-Based Access Control (RBAC) protection for sensitive tables
        // Models without a dedicated permission are content: require content.edit.
        App::requirePermission(App::permissionForModel($modelName) ?? 'content.edit');

        $config = $model::getConfig();
        $data = [];
        foreach ($config as $field => $fieldConfig) {
            if ($fieldConfig['editable'] ?? false) {
                $val = $body[$field] ?? '';
                // Numbers get the same min/max clamping as the HTML form (ModelController).
                if (\in_array($fieldConfig['type'] ?? 'text', ['number', 'int'], true)) {
                    $val = App::makeFormField($fieldConfig['type'], $field, $fieldConfig)->castSubmittedValue($body) ?? '';
                }
                // Automatically json_encode array values (such as enabled_modules checkbox arrays!)
                if (\is_array($val)) {
                    $val = \json_encode($val);
                }
                $data[$field] = $val;
            }
        }

        // Auto-generate slug if the model has a slug property and title is set (bypassed for pages which compiles slugs hierarchically)
        if ($modelName !== 'pages' && \property_exists($model, 'slug') && isset($data['title'])) {
            $inputSlug = $data['slug'] ?? '';
            if (empty($inputSlug)) {
                $data['slug'] = App::slugify($data['title']);
            } else {
                $data['slug'] = App::slugifyPath($inputSlug);
            }
        }

        if ($id && $id !== 'new') {
            // Edit existing record
            $record = $model::findInCurrentSite($id);
            if (!$record) {
                $this->respond(['success' => false, 'error' => 'Record not found'], 404);
            }
            foreach ($data as $key => $value) {
                $record->$key = $value;
            }

            try {
                $record->save();
            } catch (\InvalidArgumentException $e) {
                $this->respond(['success' => false, 'error' => $e->getMessage()], 422);
            } catch (\PDOException $e) {
                $this->respondToSaveConflict($e, $model);
            }

            Logger::log($_SESSION['user_id'] ?? null, 'update', $modelName, $id, [
                'title' => $data['title'] ?? ($data['filename'] ?? ($data['username'] ?? ''))
            ]);

            $this->respond([
                'success' => true,
                'id' => $id
            ]);
        } else {
            // Create new record
            $record = new $model($data);

            try {
                $newId = $record->save();
            } catch (\InvalidArgumentException $e) {
                $this->respond(['success' => false, 'error' => $e->getMessage()], 422);
            } catch (\PDOException $e) {
                $this->respondToSaveConflict($e, $model);
            }

            Logger::log($_SESSION['user_id'] ?? null, 'create', $modelName, $newId, [
                'title' => $data['title'] ?? ($data['filename'] ?? ($data['username'] ?? ''))
            ]);

            $this->respond([
                'success' => true,
                'id' => $newId
            ]);
        }
    }

    /**
     * Translate a save-time PDOException into a clean 409 JSON error response when it's a
     * duplicate-key integrity constraint violation (SQLSTATE 23000, e.g. a site domain or
     * username that must be unique) -- rethrows anything else, since only a duplicate-key
     * violation is a normal, expected admin-input mistake rather than a real server fault.
     *
     * Several unique columns (sites.domain, users.username/email) have no soft-delete-aware
     * partial index -- MySQL has no such thing, and the default delete action only sets
     * deleted_at rather than removing the row -- so a soft-deleted record's unique value stays
     * permanently reserved and invisible in every normal listing. Without this check, an admin
     * hits this exact conflict forever with no way to tell why, since the colliding record isn't
     * visible anywhere. So: parse the offending value/column out of the driver's own error
     * message and check whether the conflicting row is soft-deleted, and say so explicitly.
     *
     * @param \PDOException $e
     * @param string $modelClass Fully-qualified model class, to resolve its table for the lookup.
     * @return void
     * @throws \PDOException
     */
    protected function respondToSaveConflict(\PDOException $e, string $modelClass): void
    {
        if ($e->getCode() !== '23000') {
            throw $e;
        }

        $genericMessage = 'Save failed: a record with one of these unique field values (e.g. domain, username, email, or slug) already exists.';

        if (\preg_match("/Duplicate entry '(.*)' for key '(?:\\w+\\.)?(\\w+)'/", $e->getMessage(), $matches)) {
            $conflictValue = $matches[1];
            $conflictColumn = $matches[2];

            if (Security::isSafeSqlIdentifier($conflictColumn)) {
                try {
                    $reflector = new \ReflectionClass($modelClass);
                    $prop = $reflector->getProperty('tableName');
                    $prop->setAccessible(true);
                    $tableName = $prop->getValue();

                    if (Security::isKnownSqlTable($tableName) && Security::isKnownSqlColumn($tableName, $conflictColumn)) {
                        $conflictRow = DB::query("SELECT deleted_at FROM {$tableName} WHERE {$conflictColumn} = ? LIMIT 1", [$conflictValue])->fetch();

                        if ($conflictRow && !empty($conflictRow['deleted_at'])) {
                            $this->respond([
                                'success' => false,
                                'error' => "Save failed: a previously deleted record already uses this {$conflictColumn} ('{$conflictValue}'). It's hidden from normal listings but still reserves that value -- permanently delete it via Trash first, or choose a different value."
                            ], 409);
                        }
                    }
                } catch (\ReflectionException $re) {
                    // Fall through to the generic message below
                }
            }
        }

        $this->respond(['success' => false, 'error' => $genericMessage], 409);
    }
}
