<?php

/**
 * This file is part of ILIAS, a powerful learning management system
 * published by ILIAS open source e-Learning e.V.
 * ILIAS is licensed with the GPL-3.0,
 * see https://www.gnu.org/licenses/gpl-3.0.en.html
 * You should have received a copy of said license along with the
 * source code, too.
 * If this is not the case or you just want to try ILIAS, you'll find
 * us at:
 * https://www.ilias.de
 * https://github.com/ILIAS-eLearning
 *********************************************************************/

declare(strict_types=1);

namespace ILIAS\Plugin\MatrixChat\Api;

use Exception;
use ILIAS\Plugin\MatrixChat\Controller\ChatController;
use ILIAS\Plugin\MatrixChat\Model\MatrixRoom;
use ILIAS\Plugin\MatrixChat\Model\MatrixUser;
use ILIAS\Plugin\MatrixChat\Model\MatrixUserPowerLevel;
use ILIAS\Plugin\MatrixChat\Model\PluginConfig;
use ILIAS\Plugin\MatrixChat\Model\Room\MatrixSpace;
use ilLogger;
use ilMatrixChatPlugin;
use ilProxySettings;
use JsonException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

class MatrixApi
{
    private static ?MatrixUser $admin_user = null;
    private static ?MatrixUser $rest_api_user = null;
    private readonly HttpClientInterface $client;
    private readonly ilMatrixChatPlugin $plugin;
    private readonly ilLogger $logger;

    public function __construct(
        private readonly PluginConfig $plugin_config,
        private readonly float $request_timeout = 3,
        ?ilMatrixChatPlugin $plugin = null,
        ?ilLogger $logger = null
    ) {
        $options = [];
        if (ilProxySettings::_getInstance()->isActive()) {
            $proxy_host = ilProxySettings::_getInstance()->getHost();
            $proxy_port = ilProxySettings::_getInstance()->getPort();
            if ($proxy_host) {
                $options["proxy"] = $proxy_host . ($proxy_port ? ":$proxy_port" : '');
            }
        }
        $this->client = HttpClient::create($options);

        if (!$plugin) {
            $plugin = ilMatrixChatPlugin::getInstance();
        }
        $this->plugin = $plugin;

        if (!$logger) {
            global $DIC;
            $logger = $DIC->logger()->root();
        }
        $this->logger = $logger;
    }

    /**
     * @throws MatrixApiException
     */
    protected function sendRequest(
        string $api_call,
        bool $requires_auth = true,
        string $method = "GET",
        array $body = [],
        bool $use_rest_api_user_auth = false,
        ?string $overwrite_api_token = null,
        bool $log_api_error = true
    ): MatrixApiResponse {
        $options = [
            "timeout" => $this->request_timeout
        ];

        if ($requires_auth) {
            if (is_string($overwrite_api_token)) {
                $access_token = $overwrite_api_token;
            } else {
                $access_token = $use_rest_api_user_auth ? $this->getRestApiUserAccessToken() : $this->getAdminAccessToken();
            }

            if (!$access_token) {
                //Don't log error when request send is trying to login the admin
                //(As it's already clear the access token won't be available yet)
                //In theory should never get called because login does not require prior auth.
                if (
                    $api_call === "/_matrix/client/v3/login"
                    || !isset($body["device_id"])
                    || $body["device_id"] !== "ilias_matrix_chat_device_bot"
                ) {
                    $this->logApiError($api_call, "Access token missing but required");
                    throw new MatrixApiException(
                        "ADMIN_AUTH_ERROR",
                        "Missing admin access token. Login probably failed."
                    );
                }
            }
            $options["auth_bearer"] = $access_token;
        }

        if ($body !== []) {
            try {
                $options["body"] = json_encode($body, JSON_THROW_ON_ERROR);
            } catch (JsonException $ex) {
                $this->logApiError($api_call, "JSON_ENCODE error", $ex);
                throw new MatrixApiException("JSON_ERROR", $ex->getMessage());
            }
        }

        $status_code = "UNKNOWN";
        try {
            $request = $this->client->request($method, $this->getApiUrl($api_call), $options);
            $status_code = $request->getStatusCode();
            $content = $request->getContent(false);
        } catch (Throwable $ex) {
            $this->logApiError($api_call, " | Status-Code: $status_code", $ex);
            throw new MatrixApiException("REQUEST_ERROR", $ex->getMessage(), $ex->getCode());
        }

        try {
            $response_data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $ex) {
            $this->logApiError(
                $api_call,
                "Error occurred while decoding response json data | Status-Code: $status_code",
                $ex
            );
            throw new MatrixApiException("JSON_ERROR", $ex->getMessage(), $ex->getCode());
        }

        if (isset($response_data["errcode"])) {
            $ex = new MatrixApiException($response_data["errcode"], $response_data["error"]);
            if ($log_api_error) {
                switch ($response_data["errcode"]) {
                    case "M_LIMIT_EXCEEDED":
                        $this->logApiError(
                            $api_call,
                            "Matrix API Request limit reached. Consider removing ratelimit for admin & rest-api user"
                        );
                        break;
                    case "M_NOT_FOUND":
                        if (str_contains($api_call, "/state/m.room.member")) {
                            //Assume never invited so state is null for user in room
                            return new MatrixApiResponse(200, [
                                "displayname" => "",
                                "membership" => ChatController::USER_STATUS_NO_INVITE
                            ]);
                        }

                        $this->logApiError($api_call, "Matrix-Error Code '{$response_data["errcode"]}'", $ex);
                        break;
                    default:
                        $this->logApiError($api_call, "Matrix-Error Code '{$response_data["errcode"]}'", $ex);
                        break;
                }
            }
            throw $ex;
        }
        return new MatrixApiResponse($status_code, $response_data);
    }

    private function getApiUrl(string $api_call): string
    {
        return $this->plugin_config->getMatrixServerUrl() . "/" . ltrim($api_call, "/");
    }

    public function checkRestApiUser(): bool
    {
        try {
            return (bool) $this->getRestApiUser()->getAccessToken();
        } catch (Throwable $ex) {
            $this->logger->error("Checking Rest-API User failed. Ex.: {$ex->getMessage()}");
            return false;
        }
    }

    public function checkAdminUser(): bool
    {
        try {
            return (bool) $this->getAdminUser()->getAccessToken();
        } catch (Throwable $ex) {
            $this->logger->error("Checking Admin User failed. Ex.: {$ex->getMessage()}");
            return false;
        }
    }

    protected function getAdminAccessToken(): string
    {
        try {
            return $this->getAdminUser()->getAccessToken();
        } catch (Throwable $ex) {
            $this->logger->error("Unable to retrieve Admin User access token. Ex.: {$ex->getMessage()}");
            return "";
        }
    }

    protected function getRestApiUserAccessToken(): string
    {
        try {
            return $this->getRestApiUser()->getAccessToken();
        } catch (Throwable $ex) {
            $this->logger->error("Unable to retrieve Rest-API User access token. Ex.: {$ex->getMessage()}");
            return "";
        }
    }

    public function getRestApiUser(): MatrixUser
    {
        self::$rest_api_user ??= $this->apiTokenLogin(
            $this->plugin->getPluginConfig()->getMatrixRestApiUserApiToken()
        );

        return self::$rest_api_user;
    }

    public function getAdminUser(): MatrixUser
    {
        self::$admin_user ??= $this->apiTokenLogin(
            $this->plugin->getPluginConfig()->getMatrixAdminApiToken(),
        );

        return self::$admin_user;
    }

    public function getSpace(string $matrix_space_id): ?MatrixSpace
    {
        try {
            $response = $this->sendRequest(
                "/_synapse/admin/v1/rooms/$matrix_space_id"
            );
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to retrieve space '$matrix_space_id'.");
            return null;
        }

        return new MatrixSpace(
            $matrix_space_id,
            $response->getResponseDataValue("name"),
            $this->getRoomMembers($matrix_space_id)
        );
    }

    public function getRoom(string $matrix_room_id): ?MatrixRoom
    {
        try {
            $response = $this->sendRequest(
                "/_synapse/admin/v1/rooms/$matrix_room_id"
            );
            if ($response->getResponseDataValue("room_type") === null && $response->getResponseDataValue("name") === null) {
                throw new Exception("Faulty room");
            }
        } catch (MatrixApiException|Exception) {
            $this->logger->error("Error occurred while trying to retrieve room '$matrix_room_id'.");
            return null;
        }

        return new MatrixRoom(
            $response->getResponseDataValue("room_id"),
            $response->getResponseDataValue("name"),
            $this->getRoomMembers($matrix_room_id)
        );
    }

    /** @return string[] */
    public function getRoomMembers(string $room_id): array
    {
        try {
            $response = $this->sendRequest("/_synapse/admin/v1/rooms/$room_id/members");
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to retrieve room members for room '$room_id'.");
            return [];
        }

        return $response->getResponseDataValue("members");
    }

    public function inviteUserToRoom(MatrixUser $matrix_user, MatrixRoom $matrix_room, ?int $power_level = null): bool
    {
        if ($matrix_room->isMember($matrix_user)) {
            if ($power_level !== null) {
                $this->addUserPowerLevelOnRoom($matrix_room, $matrix_user->getId(), $power_level);
            }
            return true;
        }
        try {
            $response = $this->sendRequest(
                "/_matrix/client/v3/rooms/{$matrix_room->getId()}/invite",
                true,
                "POST",
                [
                    "user_id" => $matrix_user->getId(),
                ],
                true
            );
            $success = $response->getStatusCode() === 200;

            if ($success && $power_level !== null) {
                $this->addUserPowerLevelOnRoom($matrix_room, $matrix_user->getId(), $power_level);
            }

            return $success;
        } catch (MatrixApiException) {
            $room_type = $matrix_room instanceof MatrixSpace ? "space" : "room";

            $this->logger->error(sprintf(
                "Error occurred while trying to invite user '%s' to $room_type '%s'",
                $matrix_user->getId(),
                $matrix_room->getId()
            ));
            return false;
        }
    }

    /*
        public function addUserToRoom(MatrixUser $matrix_user, MatrixRoom $matrix_room): bool
        {
            try {
                $response = $this->sendRequest(
                    "/_synapse/admin/v1/join/{$matrix_room->getId()}",
                    true,
                    "POST",
                    [
                        "user_id" => $matrix_user->getId(),
                    ],
                );
            } catch (MatrixApiException $ex) {
                //Todo: If admin user is not in room, he can't invite himself.
                //Todo: Find any user in the room. Login as that user (https://matrix-org.github.io/synapse/latest/admin_api/user_admin_api.html#login-as-a-user)
                //Todo: Then invite the admin user using that user.
                //Todo: Then make the admin user an admin using: https://matrix-org.github.io/synapse/latest/admin_api/rooms.html#make-room-admin-api
                return false;
            }

            return true;
        }
    */
    public function userExists(string $matrix_user_id): bool
    {
        try {
            return $this->sendRequest(
                "/_synapse/admin/v2/users/$matrix_user_id"
            )->getResponseData() !== [];
        } catch (MatrixApiException $ex) {
            if ($ex->getErrorCode() !== "M_NOT_FOUND") {
                $this->logger->error("Error occurred while trying to check if user '$matrix_user_id' exists.");
            }
            return false;
        }
    }

    public function usernameAvailable(string $username): bool
    {
        try {
            $response = $this->sendRequest(
                "/_synapse/admin/v1/username_available?username=$username",
                true,
                "GET",
                [],
                false,
                null,
                false
            );
            return $response->getResponseDataValue("available");
        } catch (MatrixApiException) {
            return false;
        }
    }

    public function retrieveNonce(): ?string
    {
        try {
            return $this->sendRequest("/_synapse/admin/v1/register")->getResponseDataValue("nonce");
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to retrieve nonce from server");
            return null;
        }
    }

    public function getUser(string $matrix_user_id): MatrixUser
    {
        $exists = false;
        $display_name = "";
        try {
            $profile = $this->getMatrixUserProfile($matrix_user_id);
            $exists = true;
            $display_name = $profile["displayname"];
        } catch (MatrixApiException) {
            //Assume account not yet created
        }

        return new MatrixUser($matrix_user_id, $display_name, $exists);
    }

    public function removeUserFromRoom(string $matrix_user_id, MatrixRoom $room, string $reason): bool
    {
        try {
            $this->sendRequest(
                "/_matrix/client/v3/rooms/{$room->getId()}/kick",
                true,
                "POST",
                [
                    "reason" => $reason,
                    "user_id" => $matrix_user_id,
                ],
                true
            );

            $this->removeUserPowerLevelOnRoom($room, $matrix_user_id);

            return true;
        } catch (MatrixApiException) {
            $this->logger->error(sprintf(
                "Error occurred while trying to remove user '%s' from room '%s' with reason '%s'.",
                $matrix_user_id,
                $room->getId(),
                $reason
            ));
            return false;
        }
    }

    public function changePassword(string $matrix_user_id, $new_password): bool
    {
        try {
            //Trying to update a non-existing user will create a new user.
            if (!$this->userExists($matrix_user_id)) {
                return false;
            }

            $this->sendRequest(
                "/_synapse/admin/v2/users/$matrix_user_id",
                true,
                "PUT",
                [
                    "password" => $new_password,
                    "logout_devices" => true
                ],
            );
            return true;
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to change password of user '$matrix_user_id'");
            return false;
        }
    }

    public function deleteRoom(MatrixRoom $room, string $reason = "", bool $purge = false, bool $block = false): bool
    {
        try {
            //Kick users before removing room, otherwise users are not removed from the room (except user that created the room)
            foreach ($room->getMembers() as $matrix_account_id) {
                if ($matrix_account_id === $this->getRestApiUser()->getId()) {
                    //skip the user that created the room
                    continue;
                }
                if (!$this->removeUserFromRoom($matrix_account_id, $room, "Room deleted")) {
                    $this->logger->error(sprintf(
                        "Error occurred while trying to delete room '%s'. Unable to remove user '%s'. From room before deleting room. Room may still exist after deletion as not every user was removed first",
                        $room->getId(),
                        $matrix_account_id
                    ));
                }
            }
            $this->sendRequest(
                "/_synapse/admin/v1/rooms/{$room->getId()}",
                true,
                "DELETE",
                ["message" => $reason, "purge" => $purge, "block" => $block],
            );
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to delete room '{$room->getId()}' with reason '$reason'");
            return false;
        }

        return true;
    }

    public function apiTokenLogin(string $api_token): ?MatrixUser
    {
        try {
            $response = $this->sendRequest("/_matrix/client/v3/account/whoami", true, "GET", [], false, $api_token);
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to login user with api-token");
            return null;
        }

        $user_id = $response->getResponseDataValue("user_id");

        try {
            $matrix_user_profile = $this->getMatrixUserProfile($user_id);
            $display_name = $matrix_user_profile["displayname"];
        } catch (MatrixApiException) {
            $display_name = "";
            $this->logger->error("Error occurred while trying to retrieve profile for user '$user_id'. Assuming displayname as empty");
        }

        return (new MatrixUser(
            $user_id,
            $display_name,
            true
        ))
            ->setAccessToken($api_token)
            ->setDeviceId($response->getResponseDataValue("device_id"));
    }

    /**
     * ToDo: In the future this may no longer be usuable (https://github.com/matrix-org/matrix-spec-proposals/blob/hughns/delegated-oidc-architecture/proposals/3861-delegated-oidc-architecture.md)
     */
    public function login(string $username, string $password, string $device_id): ?MatrixUser
    {
        try {
            $response = $this->sendRequest("/_matrix/client/v3/login", false, "POST", [
                "type" => "m.login.password",
                "user" => $username,
                "password" => $password,
                "device_id" => $device_id
            ]);
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to login user with username '$username'");
            return null;
        }

        $user_id = $response->getResponseDataValue("user_id");

        try {
            $matrix_user_profile = $this->getMatrixUserProfile($user_id);
            $display_name = $matrix_user_profile["displayname"];
        } catch (MatrixApiException) {
            $display_name = "";
            $this->logger->error("Error occurred while trying to retrieve profile for user '$user_id'. Assuming displayname as empty");
        }

        return (new MatrixUser(
            $user_id,
            $display_name,
            true
        ))
            ->setAccessToken($response->getResponseDataValue("access_token"))
            ->setDeviceId($device_id);
    }

    /**
     * ToDo: In the future this may no longer be usuable (https://github.com/matrix-org/matrix-spec-proposals/blob/hughns/delegated-oidc-architecture/proposals/3861-delegated-oidc-architecture.md)
     */
    public function loginUserWithAdmin(string $matrix_user_id): ?MatrixUser
    {
        try {
            $this->sendRequest(
                "/_synapse/admin/v1/users/$matrix_user_id/login",
                true,
                "POST"
            );
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to login into user '$matrix_user_id' through the Admin-API");
            return null;
        }

        try {
            $display_name = $this->getMatrixUserProfile($matrix_user_id)["displayname"];
        } catch (MatrixApiException) {
            $display_name = "";
            $this->logger->error("Error occurred while trying to retrieve profile for user '$matrix_user_id'. Assuming displayname as empty");
        }

        return (new MatrixUser($matrix_user_id, $display_name, true));
    }

    public function createSpace(string $name): ?MatrixSpace
    {
        try {
            $response = $this->sendRequest(
                "/_matrix/client/v3/createRoom",
                true,
                "POST",
                [
                    "name" => $name,
                    "preset" => "private_chat",
                    "visibility" => "private",
                    "creation_content" => [
                        "type" => "m.space"
                    ],
                    "initial_state" => [
                        [
                            "type" => "m.room.history_visibility",
                            "content" => [
                                "history_visibility" => "invited"
                            ]
                        ]
                    ],
                    "topic" => "",
                    "power_level_content_override" => [
                        "ban" => 100,
                        "events_default" => 0,
                        "invite" => 100,
                        "kick" => 100,
                        "redact" => 100,
                        "state_default" => 100,
                        "users_default" => 0
                    ]
                ],
                true
            );
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to create space with name '$name'");
            return null;
        }

        $matrix_room_id = $response->getResponseDataValue("room_id");

        return new MatrixSpace(
            $matrix_room_id,
            $name,
            $this->getRoomMembers($matrix_room_id)
        );
    }

    protected function addRoomToSpace(MatrixSpace $space, MatrixRoom $room): bool
    {
        try {
            $response = $this->putRoomStateEvent($space, [
                "via" => [
                    $this->plugin->getPluginConfig()->getMatrixServerName()
                ],
                "suggested" => false,
            ], "m.space.child", $room->getId());
            return $response->getStatusCode() === 200;
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to add room '{$room->getId()}' to space '{$space->getId()}'");
            return false;
        }
    }

    /**
     * @return MatrixRoom[]
     */
    public function getRooms(?string $search_term = null, bool $with_members = true, string $type = null): array
    {
        try {
            $response = $this->sendRequest(
                "/_synapse/admin/v1/rooms"
                . ($search_term ? "?search_term=" . urlencode($search_term) : "")
            );
        } catch (MatrixApiException $ex) {
            $this->logger->error("Error occurred trying to determine spaces for autocomplete. Ex.: {$ex->getMessage()}");
            return [];
        }

        $rooms = [];
        foreach ($response->getResponseData()["rooms"] as $room_data) {
            $matrix_room_id = $room_data["room_id"];

            if ($type !== null && ($room_data["room_type"] ?? null) !== $type) {
                continue;
            }

            if ($type === "m.space") {
                $rooms[] = new MatrixSpace(
                    $matrix_room_id,
                    $room_data["name"] ?? "",
                    $with_members ? $this->getRoomMembers($matrix_room_id) : []
                );
                continue;
            }
            $rooms[] = new MatrixRoom(
                $matrix_room_id,
                $room_data["name"] ?? "",
                $with_members ? $this->getRoomMembers($matrix_room_id) : []
            );
        }

        return $rooms;
    }

    /**
     * @throws MatrixApiException
     */
    protected function getRoomState(MatrixRoom $room, string $event_type, string $state_key = ""): array
    {
        $response = $this->sendRequest(
            "/_matrix/client/v3/rooms/{$room->getId()}/state/$event_type" . ($state_key ? "/$state_key" : ""),
            true,
            "GET",
            [],
            true
        );
        return $response->getResponseData();
    }

    /**
     * @throws MatrixApiException
     */
    protected function putRoomStateEvent(
        MatrixRoom $room,
        array $data,
        string $event_type,
        string $state_key = ""
    ): MatrixApiResponse {
        return $this->sendRequest(
            "/_matrix/client/v3/rooms/{$room->getId()}/state/$event_type" . ($state_key ? "/$state_key" : ""),
            true,
            "PUT",
            $data,
            true
        );
    }

    public function getStatusOfUserInRoom(MatrixRoom $room, string $matrix_user_id): string
    {
        try {
            $state = $this->getRoomState($room, "m.room.member", $matrix_user_id);
            return $state["membership"];
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to retrieve status of user '$matrix_user_id' in room '{$room->getId()}'.");
            return ChatController::USER_STATUS_UNKNOWN;
        }
    }

    /**
     * @return MatrixUserPowerLevel[]
     */
    public function getUserPowerLevelOnRoom(MatrixRoom $room): array
    {
        try {
            $state = $this->getRoomState($room, "m.room.power_levels");
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to request current state of room '{$room->getId()}'");
            return [];
        }

        if (!isset($state["users"]) || !is_array($state["users"])) {
            $state["users"] = [];
        }

        $matrix_user_power_level_map = [];
        foreach ($state["users"] as $matrix_user_id => $power_level) {
            $matrix_user_power_level_map[] = new MatrixUserPowerLevel($matrix_user_id, $power_level);
        }
        return $matrix_user_power_level_map;
    }

    public function removeUserPowerLevelOnRoom(MatrixRoom $room, string $matrix_user_id): bool
    {
        $current_power_level_map = $this->getUserPowerLevelOnRoom($room);
        if ($current_power_level_map === []) {
            return true;
        }

        $new_power_level_map = [];
        foreach ($current_power_level_map as $user_power_level) {
            if ($user_power_level->getMatrixUserId() === $matrix_user_id) {
                continue;
            }

            $new_power_level_map[] = $user_power_level;
        }

        if (count($new_power_level_map) < count($current_power_level_map)) {
            return $this->setUserPowerLevelOnRoom($room, $new_power_level_map);
        }

        return true;
    }

    public function addUserPowerLevelOnRoom(MatrixRoom $room, string $matrix_user_id, int $power_level): bool
    {
        $current_power_level_map = $this->getUserPowerLevelOnRoom($room);
        if ($current_power_level_map === []) {
            return false;
        }

        $changed_map = false;
        $user_power_level_already_defined = false;
        foreach ($current_power_level_map as $user_power_level) {
            if ($user_power_level->getMatrixUserId() === $matrix_user_id) {
                $user_power_level_already_defined = true;
                if ($user_power_level->getPowerLevel() !== $power_level) {
                    $changed_map = true;
                    $user_power_level->setPowerLevel($power_level);
                }
                break;
            }
        }

        if (!$user_power_level_already_defined) {
            $current_power_level_map[] = new MatrixUserPowerLevel($matrix_user_id, $power_level);
            $changed_map = true;
        }

        if ($changed_map) {
            return $this->setUserPowerLevelOnRoom($room, $current_power_level_map);
        }

        return false;
    }

    /**
     * @param MatrixUserPowerLevel|MatrixUserPowerLevel[] $matrix_user_power_level_map
     */
    public function setUserPowerLevelOnRoom(MatrixRoom $room, array|MatrixUserPowerLevel $matrix_user_power_level_map): bool
    {
        if (!is_array($matrix_user_power_level_map)) {
            $matrix_user_power_level_map = [$matrix_user_power_level_map];
        }

        if ($matrix_user_power_level_map === []) {
            return false;
        }

        try {
            $state = $this->getRoomState($room, "m.room.power_levels");
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to request current state of room '{$room->getId()}'");
            return false;
        }

        if (!isset($state["users"]) || !is_array($state["users"])) {
            $state["users"] = [];
        }

        foreach ($matrix_user_power_level_map as $matrix_user_power_level) {
            $state["users"][$matrix_user_power_level->getMatrixUserId()] = $matrix_user_power_level->getPowerLevel();
        }

        try {
            $response = $this->putRoomStateEvent($room, $state, "m.room.power_levels");
            return $response->getStatusCode() === 200;
        } catch (MatrixApiException) {
            $power_levels_set_string = "";
            foreach ($matrix_user_power_level_map as $matrix_user_power_level) {
                $power_levels_set_string .= "- {$matrix_user_power_level->getMatrixUserId()}: {$matrix_user_power_level->getPowerLevel()}\n";
            }

            $this->logger->error("Error occurred while trying to set power levels on room '{$room->getId()}'. Power levels:\n$power_levels_set_string");
            return false;
        }
    }

    public function createRoom(string $name, bool $enable_encryption, ?MatrixSpace $parent_space): ?MatrixRoom
    {
        $initial_state = [
            [
                "type" => "m.room.history_visibility",
                "content" => [
                    "history_visibility" => "invited"
                ]
            ]
        ];

        if ($parent_space !== null) {
            $initial_state[] = [
                "type" => "m.space.parent",
                "content" => [
                    "via" => [$this->plugin->getPluginConfig()->getMatrixServerName()],
                    "canonical" => true
                ],
                "state_key" => $parent_space->getId()
            ];
        }

        $initial_state[] = [
            "type" => "m.room.join_rules",
            "content" => [
                "join_rule" => "invite"
            ]
        ];

        $post_data = [
            "name" => $name,
            "preset" => "private_chat",
            "visibility" => "private",
            "initial_state" => $initial_state,
            "power_level_content_override" => [
                "ban" => 50,
                "invite" => 50,
                "kick" => 50,
                "state_default" => 100,
            ]
        ];

        if ($enable_encryption) {
            $post_data["initial_state"][] = [
                "type" => "m.room.encryption",
                "state_key" => "",
                "content" => [
                    "algorithm" => "m.megolm.v1.aes-sha2"
                ]
            ];
        }

        try {
            $response = $this->sendRequest(
                "/_matrix/client/v3/createRoom",
                true,
                "POST",
                $post_data,
                true
            );
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to create room with name '$name' & assign to parent space '{$parent_space->getId()}'");
            return null;
        }

        $matrix_room_id = $response->getResponseDataValue("room_id");

        $matrix_room = new MatrixRoom(
            $matrix_room_id,
            $name,
            $this->getRoomMembers($matrix_room_id)
        );

        if ($parent_space && !$this->addRoomToSpace($parent_space, $matrix_room)) {
            $this->logger->error(sprintf(
                "Room was created but adding room to space as a child failed. Room will not show up under Space '%s' (%s)",
                $parent_space->getName(),
                $parent_space->getId()
            ));
        }

        return $matrix_room;
    }

    public function isOverrideRateLimit(MatrixUser $matrix_user): bool
    {
        try {
            $response = $this->sendRequest(
                "/_synapse/admin/v1/users/{$matrix_user->getId()}/override_ratelimit"
            );
            return $response->getStatusCode() === 200
                && $response->getResponseDataValue("messages_per_second") === 0
                && $response->getResponseDataValue("burst_count") === 0;
        } catch (MatrixApiException) {
            $this->logger->error(sprintf(
                "Error occurred while trying to get overwrite_ratelimit for user '%s'",
                $matrix_user->getId()
            ));
            return false;
        }
    }

    public function setOverrideRateLimit(MatrixUser $matrix_user, int $messages_per_second, int $burst_count): bool
    {
        try {
            $response = $this->sendRequest(
                "/_synapse/admin/v1/users/{$matrix_user->getId()}/override_ratelimit",
                true,
                "POST",
                [
                    "messages_per_second" => $messages_per_second,
                    "burst_count" => $burst_count
                ]
            );
            return $response->getStatusCode() === 200;
        } catch (MatrixApiException) {
            $this->logger->error(sprintf(
                "Error occurred while trying to set overwrite_ratelimit for user '%s', messages_per_second = %s & burst_count = %s",
                $matrix_user->getId(),
                $messages_per_second,
                $burst_count
            ));
            return false;
        }
    }

    /**
     * @throws MatrixApiException
     */
    public function getMatrixUserProfile(string $matrix_user_id): array
    {
        $response = $this->sendRequest("/_matrix/client/v3/profile/$matrix_user_id", false, "GET", [], true);

        return [
            "avatar_url" => $response->getResponseDataValue("avatar_url") ?: "",
            "displayname" => $response->getResponseDataValue("displayname") ?: ""
        ];
    }

    /** @return array{name:String, version:String}|null */
    public function getServerVersionInfo(): ?array
    {
        try {
            $response = $this->sendRequest("/_matrix/federation/v1/version", false);
        } catch (MatrixApiException) {
            $this->logger->error("Error occurred while trying to retrieve server version info");
            return null;
        }
        return $response->getResponseDataValue("server");
    }

    public function serverReachable(): bool
    {
        return $this->getServerVersionInfo() !== null;
    }

    protected function logApiError(string $api_call, string $message, ?Exception $ex = null): void
    {
        $this->logger->error("Matrix API request to `{$this->getApiUrl($api_call)}` failed. $message." . ($ex === null ? "" : " Ex.: {$ex->getMessage()}"));
    }
}
