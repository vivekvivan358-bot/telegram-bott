<?php
// Enable error reporting
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/error.log');

// Set timezone
date_default_timezone_set('UTC');

// Load composer dependencies
require_once __DIR__ . '/vendor/autoload.php';

use Telegram\Bot\Api;
use Telegram\Bot\Objects\Update;
use Telegram\Bot\Objects\Message;
use Telegram\Bot\Objects\User;
use Telegram\Bot\Objects\Chat;
use Telegram\Bot\Exceptions\TelegramResponseException;
use Telegram\Bot\Exceptions\TelegramSDKException;

// ---- CONFIG ----
$BOT_TOKEN = getenv('BOT_TOKEN') ?: "YOUR_BOT_TOKEN";
$OWNER_ID = getenv('OWNER_ID') ?: 123456789;

// Initialize Telegram API
try {
    $telegram = new Api($BOT_TOKEN);
} catch (TelegramSDKException $e) {
    error_log("Telegram API initialization failed: " . $e->getMessage());
    exit('Bot initialization failed');
}

// Load user data from JSON file
function loadUserData() {
    $filename = __DIR__ . '/user.json';
    if (!file_exists($filename)) {
        file_put_contents($filename, '{}');
        return [];
    }
    
    $data = file_get_contents($filename);
    if ($data === false) {
        error_log("Failed to read user.json");
        return [];
    }
    
    $decoded = json_decode($data, true);
    return is_array($decoded) ? $decoded : [];
}

// Save user data to JSON file
function saveUserData($data) {
    $filename = __DIR__ . '/user.json';
    $result = file_put_contents($filename, json_encode($data, JSON_PRETTY_PRINT));
    if ($result === false) {
        error_log("Failed to write to user.json");
    }
    return $result !== false;
}

// Webhook handler for Render web service
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = file_get_contents('php://input');
    
    if ($input === false) {
        error_log("Failed to read input data");
        http_response_code(400);
        exit;
    }
    
    $update = json_decode($input, true);
    
    if ($update && json_last_error() === JSON_ERROR_NONE) {
        handleUpdate($update);
    } else {
        error_log("Invalid JSON received: " . json_last_error_msg());
        http_response_code(400);
    }
    exit;
}

function handleUpdate($updateData) {
    global $telegram, $OWNER_ID;
    
    try {
        $update = new Update($updateData);
        $message = $update->getMessage();
        
        if (!$message) {
            // Handle other types of updates (callback queries, etc.)
            return;
        }
        
        $text = $message->getText();
        $chat = $message->getChat();
        $from = $message->getFrom();
        
        if (!$text || !$chat || !$from) {
            return;
        }
        
        $chatId = $chat->getId();
        $userId = $from->getId();
        $firstName = $from->getFirstName();
        $username = $from->getUsername();
        
        // Log the message
        error_log("Received message from {$firstName} (@{$username}): {$text}");
        
        // Handle commands
        if (strpos($text, '/') === 0) {
            $command = explode(' ', $text)[0];
            
            switch ($command) {
                case '/start':
                    handleStartCommand($telegram, $chatId, $userId, $firstName);
                    break;
                    
                case '/mute':
                    handleMuteCommand($telegram, $message, $chatId, $userId, $text, $OWNER_ID);
                    break;
                    
                case '/ban':
                    handleBanCommand($telegram, $message, $chatId, $userId, $OWNER_ID);
                    break;
                    
                case '/help':
                    handleHelpCommand($telegram, $chatId);
                    break;
                    
                case '/status':
                    handleStatusCommand($telegram, $chatId, $userId, $OWNER_ID);
                    break;
                    
                default:
                    $telegram->sendMessage([
                        'chat_id' => $chatId,
                        'text' => "❌ Unknown command. Use /help for available commands."
                    ]);
            }
        }
    } catch (Exception $e) {
        error_log("Error handling update: " . $e->getMessage());
    }
}

function handleStartCommand($telegram, $chatId, $userId, $firstName) {
    $userData = loadUserData();
    
    // Store user information
    if (!isset($userData[$userId])) {
        $userData[$userId] = [
            'first_seen' => time(),
            'first_name' => $firstName,
            'command_count' => 0
        ];
    }
    
    $userData[$userId]['last_seen'] = time();
    $userData[$userId]['command_count'] = ($userData[$userId]['command_count'] ?? 0) + 1;
    
    saveUserData($userData);
    
    $telegram->sendMessage([
        'chat_id' => $chatId,
        'text' => "🤖 Hello {$firstName}! I'm a moderation bot.\n\n"
                . "Available commands:\n"
                . "/mute <minutes> - Mute a user (reply to their message)\n"
                . "/ban - Ban a user (reply to their message)\n"
                . "/status - Check bot status\n"
                . "/help - Show this help message"
    ]);
}

function handleMuteCommand($telegram, $message, $chatId, $userId, $text, $ownerId) {
    if ($userId != $ownerId) {
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "⛔ This command can only be used by the bot owner."
        ]);
        return;
    }
    
    $replyTo = $message->getReplyToMessage();
    if (!$replyTo) {
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "⚠ Please reply to a user's message with /mute <minutes>"
        ]);
        return;
    }
    
    $args = explode(' ', $text);
    if (count($args) < 2) {
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "⚠ Usage: /mute <minutes>\nExample: /mute 10"
        ]);
        return;
    }
    
    $minutes = intval($args[1]);
    if ($minutes <= 0 || $minutes > 1440) {
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "⚠ Please specify minutes between 1 and 1440 (24 hours)"
        ]);
        return;
    }
    
    $targetUser = $replyTo->getFrom();
    $targetUserId = $targetUser->getId();
    $targetFirstName = $targetUser->getFirstName();
    
    try {
        $untilDate = time() + ($minutes * 60);
        
        $telegram->restrictChatMember([
            'chat_id' => $chatId,
            'user_id' => $targetUserId,
            'permissions' => json_encode([
                'can_send_messages' => false,
                'can_send_media_messages' => false,
                'can_send_polls' => false,
                'can_send_other_messages' => false,
                'can_add_web_page_previews' => false,
                'can_change_info' => false,
                'can_invite_users' => false,
                'can_pin_messages' => false
            ]),
            'until_date' => $untilDate
        ]);
        
        // Store mute information
        $userData = loadUserData();
        if (!isset($userData[$targetUserId])) {
            $userData[$targetUserId] = [];
        }
        $userData[$targetUserId]['muted'] = [
            'by' => $userId,
            'at' => time(),
            'until' => $untilDate,
            'minutes' => $minutes
        ];
        saveUserData($userData);
        
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "✅ User {$targetFirstName} muted for {$minutes} minutes."
        ]);
        
    } catch (TelegramResponseException $e) {
        error_log("Mute error: " . $e->getMessage());
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "❌ Error: I need admin permissions to mute users."
        ]);
    } catch (Exception $e) {
        error_log("Mute error: " . $e->getMessage());
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "❌ Error: " . $e->getMessage()
        ]);
    }
}

function handleBanCommand($telegram, $message, $chatId, $userId, $ownerId) {
    if ($userId != $ownerId) {
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "⛔ This command can only be used by the bot owner."
        ]);
        return;
    }
    
    $replyTo = $message->getReplyToMessage();
    if (!$replyTo) {
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "⚠ Please reply to a user's message with /ban"
        ]);
        return;
    }
    
    $targetUser = $replyTo->getFrom();
    $targetUserId = $targetUser->getId();
    $targetFirstName = $targetUser->getFirstName();
    
    try {
        $telegram->banChatMember([
            'chat_id' => $chatId,
            'user_id' => $targetUserId
        ]);
        
        // Store ban information
        $userData = loadUserData();
        if (!isset($userData[$targetUserId])) {
            $userData[$targetUserId] = [];
        }
        $userData[$targetUserId]['banned'] = [
            'by' => $userId,
            'at' => time()
        ];
        saveUserData($userData);
        
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "🚫 User {$targetFirstName} has been banned."
        ]);
        
    } catch (TelegramResponseException $e) {
        error_log("Ban error: " . $e->getMessage());
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "❌ Error: I need admin permissions to ban users."
        ]);
    } catch (Exception $e) {
        error_log("Ban error: " . $e->getMessage());
        $telegram->sendMessage([
            'chat_id' => $chatId,
            'text' => "❌ Error: " . $e->getMessage()
        ]);
    }
}

function handleHelpCommand($telegram, $chatId) {
    $telegram->sendMessage([
        'chat_id' => $chatId,
        'text' => "🤖 Bot Help\n\n"
                . "Available commands:\n"
                . "/start - Start the bot\n"
                . "/mute <minutes> - Mute a user (reply to message)\n"
                . "/ban - Ban a user (reply to message)\n"
                . "/status - Check bot status\n"
                . "/help - Show this help message\n\n"
                . "Note: Only the bot owner can use moderation commands."
    ]);
}

function handleStatusCommand($telegram, $chatId, $userId, $ownerId) {
    $userData = loadUserData();
    $totalUsers = count($userData);
    $isOwner = ($userId == $ownerId);
    
    $statusMessage = "🤖 Bot Status\n"
                   . "✅ Online and working\n"
                   . "👥 Total users: {$totalUsers}";
    
    if ($isOwner) {
        $mutedCount = 0;
        $bannedCount = 0;
        
        foreach ($userData as $user) {
            if (isset($user['muted'])) $mutedCount++;
            if (isset($user['banned'])) $bannedCount++;
        }
        
        $statusMessage .= "\n🔇 Muted users: {$mutedCount}"
                       . "\n🚫 Banned users: {$bannedCount}"
                       . "\n👑 You are the bot owner";
    }
    
    $telegram->sendMessage([
        'chat_id' => $chatId,
        'text' => $statusMessage
    ]);
}

// For web service, handle the request
if (php_sapi_name() !== 'cli') {
    // This is a web request
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        // Show basic information page
        header('Content-Type: text/plain');
        echo "Telegram Bot Server\n";
        echo "Status: Online\n";
        echo "Time: " . date('Y-m-d H:i:s') . "\n";
        echo "PHP Version: " . PHP_VERSION . "\n";
        
        // Check if bot token is set
        if ($BOT_TOKEN === "YOUR_BOT_TOKEN") {
            echo "\n⚠ WARNING: BOT_TOKEN is not set properly!\n";
        }
        
        if ($OWNER_ID === 123456789) {
            echo "⚠ WARNING: OWNER_ID is not set properly!\n";
        }
    }
} else {
    // CLI mode (polling) - for testing
    echo "Starting bot in polling mode...\n";
    
    while (true) {
        try {
            $updates = $telegram->getUpdates();
            
            foreach ($updates as $update) {
                handleUpdate($update->toArray());
                // Mark update as processed
                $telegram->getUpdates(['offset' => $update->getUpdateId() + 1]);
            }
            
            sleep(1);
            
        } catch (Exception $e) {
            error_log("Polling error: " . $e->getMessage());
            sleep(5); // Wait before retrying
        }
    }
}