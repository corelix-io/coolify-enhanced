<?php

namespace CorelixIo\Platform\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use CorelixIo\Platform\Services\AccessGrantService;
use CorelixIo\Platform\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

/**
 * Project access API on top of upstream access grants (ADR-0003 Area 1). Paths, request and
 * response shapes are those of the project_user API; levels map view_only→read, deploy→deploy,
 * full_access→write+delete. List rows gain a `grants` field with the raw grants in the project.
 */
class PermissionsController extends Controller
{
    #[OA\Get(
        summary: 'List Project Access',
        description: 'Get all users with access to a project.',
        path: '/projects/{uuid}/access',
        operationId: 'list-project-access',
        security: [['bearerAuth' => []]],
        tags: ['Permissions'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'Project UUID', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'List of users with project access.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function listProjectAccess(Request $request)
    {
        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }

        if ($denied = $this->denyUnlessTeamAdmin($request->user(), $teamId)) {
            return $denied;
        }

        $project = AccessGrantService::findProject($teamId, (string) $request->uuid);
        if (! $project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        return response()->json(serializeApiResponse(collect(AccessGrantService::listProjectAccess($teamId, $project))));
    }

    #[OA\Post(
        summary: 'Grant Project Access',
        description: 'Grant a user access to a project.',
        path: '/projects/{uuid}/access',
        operationId: 'grant-project-access',
        security: [['bearerAuth' => []]],
        tags: ['Permissions'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'Project UUID', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 201, description: 'Access granted successfully.'),
            new OA\Response(response: 400, ref: '#/components/responses/400'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function grantProjectAccess(Request $request)
    {
        $allowedFields = ['user_id', 'permission_level'];

        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }

        if ($denied = $this->denyUnlessTeamAdmin($request->user(), $teamId)) {
            return $denied;
        }

        $return = validateIncomingRequest($request);
        if ($return instanceof \Illuminate\Http\JsonResponse) {
            return $return;
        }

        $validator = Validator::make($request->all(), [
            // No `exists:users,id`: it would tell a team admin which user ids exist instance-wide.
            // A missing user is simply "not a member of this team" (COR-161).
            'user_id' => ['required', 'integer'],
            'permission_level' => ['sometimes', 'string', 'in:view_only,deploy,full_access'],
        ]);

        $extraFields = array_diff(array_keys($request->all()), $allowedFields);
        if ($validator->fails() || ! empty($extraFields)) {
            $errors = $validator->errors();
            if (! empty($extraFields)) {
                foreach ($extraFields as $field) {
                    $errors->add($field, 'This field is not allowed.');
                }
            }

            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $errors,
            ], 422);
        }

        $project = AccessGrantService::findProject($teamId, (string) $request->uuid);
        if (! $project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        $result = AccessGrantService::grantProjectAccess($teamId, $project, (int) $request->user_id, $request->permission_level ?? 'view_only', 'api');

        return match ($result['status']) {
            'not_member' => response()->json(['message' => 'User is not a member of this team.'], 400),
            'exists' => response()->json(['message' => 'User already has access to this project.'], 400),
            default => response()->json([
                'message' => 'Access granted successfully.',
                'id' => $result['id'],
            ], 201),
        };
    }

    #[OA\Patch(
        summary: 'Update Project Access',
        description: 'Update user permissions on a project.',
        path: '/projects/{uuid}/access/{user_id}',
        operationId: 'update-project-access',
        security: [['bearerAuth' => []]],
        tags: ['Permissions'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'Project UUID', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'user_id', in: 'path', required: true, description: 'User ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Access updated successfully.'),
            new OA\Response(response: 400, ref: '#/components/responses/400'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function updateProjectAccess(Request $request)
    {
        $allowedFields = ['permission_level'];

        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }

        if ($denied = $this->denyUnlessTeamAdmin($request->user(), $teamId)) {
            return $denied;
        }

        $return = validateIncomingRequest($request);
        if ($return instanceof \Illuminate\Http\JsonResponse) {
            return $return;
        }

        $validator = Validator::make($request->all(), [
            'permission_level' => ['required', 'string', 'in:view_only,deploy,full_access'],
        ]);

        $extraFields = array_diff(array_keys($request->all()), $allowedFields);
        if ($validator->fails() || ! empty($extraFields)) {
            $errors = $validator->errors();
            if (! empty($extraFields)) {
                foreach ($extraFields as $field) {
                    $errors->add($field, 'This field is not allowed.');
                }
            }

            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $errors,
            ], 422);
        }

        $project = AccessGrantService::findProject($teamId, (string) $request->uuid);
        if (! $project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        $result = AccessGrantService::updateProjectAccess($teamId, $project, (int) $request->user_id, $request->permission_level, 'api');
        if (! in_array($result['status'], ['updated', 'unchanged'], true)) {
            return response()->json(['message' => 'User access not found.'], 404);
        }

        return response()->json(['message' => 'Access updated successfully.']);
    }

    #[OA\Delete(
        summary: 'Revoke Project Access',
        description: 'Revoke user access to a project.',
        path: '/projects/{uuid}/access/{user_id}',
        operationId: 'revoke-project-access',
        security: [['bearerAuth' => []]],
        tags: ['Permissions'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'Project UUID', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'user_id', in: 'path', required: true, description: 'User ID', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Access revoked successfully.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function revokeProjectAccess(Request $request)
    {
        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }

        if ($denied = $this->denyUnlessTeamAdmin($request->user(), $teamId)) {
            return $denied;
        }

        $project = AccessGrantService::findProject($teamId, (string) $request->uuid);
        if (! $project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        // A missing user and a non-member get the same 404: a separate "User not found" let a
        // team admin enumerate user ids across the instance (COR-161).
        $result = AccessGrantService::revokeProjectAccess($teamId, $project, (int) $request->user_id, 'api');
        if ($result['status'] !== 'revoked') {
            return response()->json(['message' => 'User access not found.'], 404);
        }

        return response()->json(['message' => 'Access revoked successfully.']);
    }

    #[OA\Get(
        summary: 'Check User Permission',
        description: 'Check if a user has a specific permission on a project.',
        path: '/projects/{uuid}/access/{user_id}/check',
        operationId: 'check-project-permission',
        security: [['bearerAuth' => []]],
        tags: ['Permissions'],
        parameters: [
            new OA\Parameter(name: 'uuid', in: 'path', required: true, description: 'Project UUID', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'user_id', in: 'path', required: true, description: 'User ID', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'permission', in: 'query', required: true, description: 'Permission to check', schema: new OA\Schema(type: 'string', enum: ['view', 'deploy', 'manage', 'delete'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Permission check result.'),
            new OA\Response(response: 400, ref: '#/components/responses/400'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function checkPermission(Request $request)
    {
        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }

        if ($denied = $this->denyUnlessTeamAdmin($request->user(), $teamId)) {
            return $denied;
        }

        $permission = $request->query('permission');
        if (! in_array($permission, ['view', 'deploy', 'manage', 'delete'])) {
            return response()->json(['message' => 'Invalid permission type.'], 400);
        }

        $project = AccessGrantService::findProject($teamId, (string) $request->uuid);
        if (! $project) {
            return response()->json(['message' => 'Project not found.'], 404);
        }

        // Unknown user ids land here too, with the same 400 (COR-161).
        $hasPermission = AccessGrantService::checkProjectPermission($teamId, $project, (int) $request->user_id, $permission);
        if ($hasPermission === null) {
            return response()->json(['message' => 'User is not a member of this team.'], 400);
        }

        return response()->json(['has_permission' => $hasPermission]);
    }

    /**
     * @return \Illuminate\Http\JsonResponse|null
     */
    protected function denyUnlessTeamAdmin(User $user, int $teamId): ?\Illuminate\Http\JsonResponse
    {
        if (PermissionService::isTeamAdmin($user, $teamId)) {
            return null;
        }

        return response()->json(['message' => 'Unauthorized. Admin or owner role required.'], 403);
    }
}
