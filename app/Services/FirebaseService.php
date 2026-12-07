<?php

namespace App\Services;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Http;
use App\Models\User;
use PHPUnit\Util\Test;

class FirebaseService
{
  protected string $projectId;
  protected string $credentialsPath;

  public function __construct()
  {
    $this->projectId = config('services.fcm.project_id') ?? 'N/A';
    
    $this->credentialsPath = base_path(config('services.fcm.credentials'));

    if (!file_exists($this->credentialsPath)) {
      throw new \RuntimeException("Firebase credentials file not found at {$this->credentialsPath}");
    }
  }

  /**
   * Get an OAuth2 access token using the service account JSON
   */
  protected function getAccessToken(): string
  {
    $scopes = ['https://www.googleapis.com/auth/firebase.messaging']; // required scope :contentReference[oaicite:2]{index=2}

    $creds = new ServiceAccountCredentials($scopes, $this->credentialsPath);

    $token = $creds->fetchAuthToken();

    if (!isset($token['access_token'])) {
      throw new \RuntimeException('Unable to fetch access token for FCM.');
    }

    return $token['access_token'];
  }

  /**
   * Send a notification to a single device token
   */
  public function sendToDevice(string $token, string $title, string $body, array $data = []): array
  {
    // Check if user has notifications enabled
    $user = User::where('fcm_token', $token)->first();
    if ($user && !$user->enable_notification) {
        return [];
    }

    // FCM v1 takes only strings in data and rejects the whole message
    // otherwise (a deleted task sends type and id as null): drop the nulls
    // and turn everything else into a string.
    $data = array_map(
      fn ($value) => is_scalar($value) ? (string) $value : json_encode($value),
      array_filter($data, fn ($value) => $value !== null)
    );

    $accessToken = $this->getAccessToken();

    $url = sprintf(
      'https://fcm.googleapis.com/v1/projects/%s/messages:send',
      $this->projectId
    );

    $payload = [
      'message' => [
        'token' => $token,
 
        'android' => [
          'priority' => 'high',
          // Android draws this one itself from the system channel, so the
          // alert still appears when the app is killed and no JS handler
          // gets to run. 'default' is the Notifee channel the app creates
          // (HIGH importance). If it is missing FCM falls back to a
          // low-importance channel, so the alert still shows but arrives
          // silently.
          'notification' => [
            'channel_id' => 'default',
          ],
        ],
        // Shown in system tray (notification message)
        'notification' => [
          'title' => $title,
          'body' => $body,
        ],

        // Custom key/value pairs (data message)
        'data' => (object)$data,
      ],
    ];

    $response = Http::withToken($accessToken)   // Authorization: Bearer <token>
      ->acceptJson()
      ->post($url, $payload);

    if ($response->failed()) {
      if ($this->tokenIsDead($response->json() ?? [])) {
        // The phone's token no longer works (app removed or reinstalled,
        // data cleared, or the token came from another Firebase project).
        // That's normal, so clear it instead of raising an error: the phone
        // sends a new token the next time the app opens.
        $cleared = User::where('fcm_token', $token)->update(['fcm_token' => null]);
        \Log::warning('FCM token no longer valid, cleared', [
          'status' => $response->status(),
          'users_cleared' => $cleared,
          'error_code' => $this->errorCode($response->json() ?? []),
        ]);
      } else {
        \Log::error('FCM v1 sendToDevice failed', [
          'status' => $response->status(),
          'user_id' => $user?->id,
          'body' => $response->body(),
        ]);
      }
    }

    // Successful response looks like: { "name": "projects/xxx/messages/0:123456..." } :contentReference[oaicite:3]{index=3}
    return $response->json() ?? [];
  }

  /** FCM v1's errorCode (UNREGISTERED, SENDER_ID_MISMATCH, ...), if it sent one. */
  protected function errorCode(array $json): ?string
  {
    foreach ($json['error']['details'] ?? [] as $detail) {
      if (isset($detail['errorCode'])) {
        return $detail['errorCode'];
      }
    }

    return null;
  }

  /**
   * True when FCM says the token itself is no good: UNREGISTERED (404),
   * SENDER_ID_MISMATCH (403), or INVALID_ARGUMENT that names message.token.
   * Other INVALID_ARGUMENTs point at a bug in our payload, so they stay errors.
   */
  protected function tokenIsDead(array $json): bool
  {
    $code = $this->errorCode($json);

    if (in_array($code, ['UNREGISTERED', 'SENDER_ID_MISMATCH'], true)) {
      return true;
    }

    if ($code === 'INVALID_ARGUMENT') {
      foreach ($json['error']['details'] ?? [] as $detail) {
        foreach ($detail['fieldViolations'] ?? [] as $violation) {
          if (($violation['field'] ?? null) === 'message.token') {
            return true;
          }
        }
      }
    }

    return false;
  }

}