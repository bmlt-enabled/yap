<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\MediaController;
use App\Repositories\VoicemailRepository;
use App\Services\AuthorizationService;
use App\Services\RecordingCredentialsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Twilio\Exceptions\RestException;

/**
 * @OA\Tag(
 *     name="Voicemails",
 *     description="API Endpoints for managing voicemails"
 * )
 */
class VoicemailController extends Controller
{
    private VoicemailRepository $voicemailRepository;
    private AuthorizationService $authz;

    public function __construct(VoicemailRepository $voicemailRepository, AuthorizationService $authz)
    {
        $this->voicemailRepository = $voicemailRepository;
        $this->authz = $authz;
    }

    private function authorizeServiceBody($serviceBodyId): bool
    {
        return $this->authz->canAccessServiceBody($serviceBodyId);
    }

    /**
     * Get voicemails for a service body
     *
     * @OA\Get(
     *     path="/api/v1/voicemail",
     *     summary="Get voicemails for a service body",
     *     description="Retrieves all voicemails associated with a specific service body",
     *     operationId="getVoicemails",
     *     tags={"Voicemails"},
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(
     *         name="serviceBodyId",
     *         description="ID of the service body",
     *         required=true,
     *         in="query",
     *         @OA\Schema(
     *             type="integer",
     *             format="int64"
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Successful operation",
     *         @OA\JsonContent(
     *             @OA\Property(
     *                 property="data",
     *                 type="array",
     *                 @OA\Items(
     *                     type="object",
     *                     @OA\Property(property="callsid", type="string", example="CA1234567890"),
     *                     @OA\Property(property="pin", type="string", example="1234"),
     *                     @OA\Property(property="from_number", type="string", example="+1234567890"),
     *                     @OA\Property(property="to_number", type="string", example="+1987654321"),
     *                     @OA\Property(property="event_time", type="string", format="date-time", example="2024-03-24T12:00:00Z"),
     *                     @OA\Property(property="meta", type="object", example={"duration": "30", "url": "https://example.com/voicemail.mp3"}),
     *                     @OA\Property(property="recording_url", type="string", nullable=true, description="Signed /media proxy URL that streams the recording (Twilio media requires auth)", example="https://example.org/media?recording=...&signature=...")
     *                 )
     *             ),
     *             @OA\Property(property="hidden_count", type="integer", example=3, description="Voicemails that are only hidden from this list, so their recordings may still be in Twilio. POST /api/v1/voicemail/restore puts them back.")
     *         )
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Unauthenticated",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="Unauthenticated.")
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Service body not found",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="Service body not found.")
     *         )
     *     )
     * )
     *
     * @return JsonResponse
     */
    public function index(): JsonResponse
    {
        $serviceBodyId = request()->query('serviceBodyId');

        if (!$serviceBodyId) {
            return response()->json([
                'message' => 'Service body ID is required'
            ], 400);
        }

        // Validate serviceBodyId is numeric
        if (!is_numeric($serviceBodyId) || intval($serviceBodyId) <= 0) {
            return response()->json(['message' => 'Invalid service body ID'], 400);
        }
        $serviceBodyId = intval($serviceBodyId);

        // Check authorization
        if (!$this->authorizeServiceBody($serviceBodyId)) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        $credentials = app(RecordingCredentialsService::class);
        $voicemails = $this->voicemailRepository->get($serviceBodyId);
        // Voicemails stored before #1744 have no source.
        $oldSource = $credentials->sourceOfOldVoicemail($serviceBodyId);
        $oldMetas = array_filter(
            array_column($voicemails, 'meta'),
            fn ($meta) => is_string($meta) && !isset(json_decode($meta)->source)
        );
        $othersRecordings = $oldSource === RecordingCredentialsService::CONFIG && $oldMetas !== []
            ? $this->voicemailRepository->storedFirstElsewhere($serviceBodyId, $oldMetas)
            : [];
        $voicemails = array_map(function ($voicemail) use ($oldSource, $othersRecordings) {
            // Twilio enforces HTTP Basic Auth on recordings, so the SPA plays
            // them through the signed /media proxy rather than the raw URL.
            $meta = is_string($voicemail['meta'] ?? null) ? json_decode($voicemail['meta']) : null;
            $source = $meta->source
                ?? (isset($othersRecordings[strtolower((string) $voicemail['meta'])])
                    ? RecordingCredentialsService::NOBODY
                    : $oldSource);
            $voicemail['recording_url'] = isset($meta->url) && is_string($meta->url)
                ? MediaController::proxyUrl($meta->url, $source)
                : null;
            return $voicemail;
        }, $voicemails);

        return response()->json([
            'data' => $voicemails,
            'hidden_count' => $this->voicemailRepository->hiddenCount($serviceBodyId),
        ]);
    }

    /**
     * Restore hidden voicemails
     *
     * @OA\Post(
     *     path="/api/v1/voicemail/restore",
     *     summary="Restore hidden voicemails",
     *     description="Puts back on the admin list the voicemails of a service body that Yap before 4.5.3 only hid, so deleting them removes their Twilio recordings",
     *     operationId="restoreVoicemails",
     *     tags={"Voicemails"},
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(
     *         name="serviceBodyId",
     *         description="ID of the service body",
     *         required=true,
     *         in="query",
     *         @OA\Schema(
     *             type="integer",
     *             format="int64"
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Hidden voicemails restored",
     *         @OA\JsonContent(
     *             @OA\Property(property="restored", type="integer", example=3)
     *         )
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Unauthenticated",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="Unauthenticated.")
     *         )
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="Not authorized",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="Not authorized")
     *         )
     *     )
     * )
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function restore(Request $request): JsonResponse
    {
        $serviceBodyId = $request->query('serviceBodyId');

        if (!$serviceBodyId) {
            return response()->json([
                'message' => 'Service body ID is required'
            ], 400);
        }

        if (!is_numeric($serviceBodyId) || intval($serviceBodyId) <= 0) {
            return response()->json(['message' => 'Invalid service body ID'], 400);
        }
        $serviceBodyId = intval($serviceBodyId);

        if (!$this->authorizeServiceBody($serviceBodyId)) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        return response()->json([
            'restored' => $this->voicemailRepository->restoreHidden($serviceBodyId),
        ]);
    }

    /**
     * Delete a voicemail
     *
     * @OA\Delete(
     *     path="/api/v1/voicemail/{voicemail}",
     *     summary="Delete a voicemail",
     *     description="Permanently deletes the Twilio recording for a voicemail, then hides it from the admin list",
     *     operationId="deleteVoicemail",
     *     tags={"Voicemails"},
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(
     *         name="serviceBodyId",
     *         description="ID of the service body",
     *         required=true,
     *         in="query",
     *         @OA\Schema(
     *             type="integer",
     *             format="int64"
     *         )
     *     ),
     *     @OA\Parameter(
     *         name="voicemail",
     *         description="Call SID of the voicemail to delete",
     *         required=true,
     *         in="path",
     *         @OA\Schema(
     *             type="string"
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Voicemail deleted successfully",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="Voicemail recording permanently deleted from Twilio")
     *         )
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Unauthenticated",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="Unauthenticated.")
     *         )
     *     ),
     *     @OA\Response(
     *         response=404,
     *         description="Voicemail not found",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="Voicemail not found.")
     *         )
     *     )
     * )
     *
     * @param string $callSid
     * @return JsonResponse
     */
    public function destroy(string $callSid): JsonResponse
    {
        $serviceBodyId = request()->query('serviceBodyId');

        if (!$serviceBodyId) {
            return response()->json([
                'message' => 'Service body ID is required'
            ], 400);
        }

        // Validate serviceBodyId is numeric
        if (!is_numeric($serviceBodyId) || intval($serviceBodyId) <= 0) {
            return response()->json(['message' => 'Invalid service body ID'], 400);
        }
        $serviceBodyId = intval($serviceBodyId);

        // Check authorization
        if (!$this->authorizeServiceBody($serviceBodyId)) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        try {
            $deleted = $this->voicemailRepository->delete($serviceBodyId, $callSid);
        } catch (RestException) {
            return response()->json([
                'message' => 'Could not delete the Twilio recording'
            ], 502);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 422);
        }

        if (!$deleted) {
            return response()->json([
                'message' => 'Voicemail not found'
            ], 404);
        }

        return response()->json([
            'message' => 'Voicemail recording permanently deleted from Twilio'
        ]);
    }

    /**
     * Delete multiple voicemails
     *
     * @OA\Post(
     *     path="/api/v1/voicemail/delete",
     *     summary="Delete selected voicemails",
     *     description="Permanently deletes the Twilio recording for each selected voicemail, then hides it from the admin list",
     *     operationId="deleteVoicemails",
     *     tags={"Voicemails"},
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(
     *         name="serviceBodyId",
     *         description="ID of the service body",
     *         required=true,
     *         in="query",
     *         @OA\Schema(
     *             type="integer",
     *             format="int64"
     *         )
     *     ),
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\JsonContent(
     *             required={"callsids"},
     *             @OA\Property(
     *                 property="callsids",
     *                 type="array",
     *                 @OA\Items(type="string", example="CA1234567890")
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=200,
     *         description="Bulk delete result",
     *         @OA\JsonContent(
     *             @OA\Property(property="deleted", type="array", @OA\Items(type="string")),
     *             @OA\Property(
     *                 property="failed",
     *                 type="array",
     *                 @OA\Items(
     *                     type="object",
     *                     @OA\Property(property="callsid", type="string"),
     *                     @OA\Property(property="message", type="string")
     *                 )
     *             )
     *         )
     *     ),
     *     @OA\Response(
     *         response=400,
     *         description="No voicemails selected",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="No voicemails selected")
     *         )
     *     ),
     *     @OA\Response(
     *         response=401,
     *         description="Unauthenticated",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="Unauthenticated.")
     *         )
     *     ),
     *     @OA\Response(
     *         response=403,
     *         description="Not authorized",
     *         @OA\JsonContent(
     *             @OA\Property(property="message", type="string", example="Not authorized")
     *         )
     *     )
     * )
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function destroyMany(Request $request): JsonResponse
    {
        $serviceBodyId = $request->query('serviceBodyId');

        if (!$serviceBodyId) {
            return response()->json([
                'message' => 'Service body ID is required'
            ], 400);
        }

        if (!is_numeric($serviceBodyId) || intval($serviceBodyId) <= 0) {
            return response()->json(['message' => 'Invalid service body ID'], 400);
        }
        $serviceBodyId = intval($serviceBodyId);

        if (!$this->authorizeServiceBody($serviceBodyId)) {
            return response()->json(['message' => 'Not authorized'], 403);
        }

        $callsids = $request->input('callsids');
        if (!is_array($callsids) || count($callsids) === 0) {
            return response()->json(['message' => 'No voicemails selected'], 400);
        }

        $deleted = [];
        $failed = [];
        foreach ($callsids as $callsid) {
            if (!is_string($callsid) || $callsid === '') {
                $failed[] = ['callsid' => $callsid, 'message' => 'Invalid callsid'];
                continue;
            }

            try {
                $removed = $this->voicemailRepository->delete($serviceBodyId, $callsid);
            } catch (RestException) {
                $failed[] = ['callsid' => $callsid, 'message' => 'Could not delete the Twilio recording'];
                continue;
            } catch (RuntimeException $e) {
                $failed[] = ['callsid' => $callsid, 'message' => $e->getMessage()];
                continue;
            }

            if (!$removed) {
                $failed[] = ['callsid' => $callsid, 'message' => 'Voicemail not found'];
                continue;
            }

            $deleted[] = $callsid;
        }

        return response()->json([
            'deleted' => $deleted,
            'failed' => $failed,
        ]);
    }
}
