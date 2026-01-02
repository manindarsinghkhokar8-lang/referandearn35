<?php
// Load environment variables
$bot_token = getenv('BOT_TOKEN') ?: 'YOUR_BOT_TOKEN_HERE';
$webhook_url = getenv('WEBHOOK_URL') ?: '';
$is_webhook_set = false;

// Define constants
define('BOT_TOKEN', $bot_token);
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');
define('USERS_FILE', __DIR__ . '/../users.json');
define('ERROR_LOG', __DIR__ . '/../error.log');

// Enable error logging for web environment
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', ERROR_LOG);

// Helper functions
function logError($message) {
    $timestamp = date('Y-m-d H:i:s');
    $logMessage = "[$timestamp] $message\n";
    file_put_contents(ERROR_LOG, $logMessage, FILE_APPEND);
    // Also log to stderr for Docker
    error_log($message);
}

function sendMessage($chat_id, $text, $reply_markup = null) {
    $data = [
        'chat_id' => $chat_id,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true
    ];
    
    if ($reply_markup) {
        $data['reply_markup'] = $reply_markup;
    }
    
    $options = [
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => json_encode($data)
        ]
    ];
    
    $context = stream_context_create($options);
    $result = file_get_contents(API_URL . 'sendMessage', false, $context);
    
    if ($result === FALSE) {
        logError("Failed to send message to chat $chat_id");
    }
    
    return $result;
}

function getMainKeyboard() {
    return json_encode([
        'keyboard' => [
            [['text' => '💰 Earn']],
            [['text' => '💳 Balance'], ['text' => '🏆 Leaderboard']],
            [['text' => '👥 Referrals'], ['text' => '🏧 Withdraw']],
            [['text' => '❓ Help']]
        ],
        'resize_keyboard' => true,
        'one_time_keyboard' => false
    ]);
}

function loadUsers() {
    if (!file_exists(USERS_FILE)) {
        file_put_contents(USERS_FILE, '{}');
    }
    
    $content = file_get_contents(USERS_FILE);
    if (empty($content)) {
        return [];
    }
    
    return json_decode($content, true) ?: [];
}

function saveUsers($users) {
    $tempFile = USERS_FILE . '.tmp';
    $result = file_put_contents($tempFile, json_encode($users, JSON_PRETTY_PRINT));
    
    if ($result !== false) {
        rename($tempFile, USERS_FILE);
        chmod(USERS_FILE, 0666);
        return true;
    }
    
    logError("Failed to save users data");
    return false;
}

function setWebhook($url) {
    $webhook_url = $url . '/webhook.php';
    $result = file_get_contents(API_URL . 'setWebhook?url=' . urlencode($webhook_url));
    $response = json_decode($result, true);
    
    if ($response['ok']) {
        logError("Webhook set successfully: $webhook_url");
        return true;
    } else {
        logError("Failed to set webhook: " . $response['description']);
        return false;
    }
}

function deleteWebhook() {
    $result = file_get_contents(API_URL . 'deleteWebhook');
    $response = json_decode($result, true);
    
    if ($response['ok']) {
        logError("Webhook deleted successfully");
        return true;
    } else {
        logError("Failed to delete webhook");
        return false;
    }
}

function processUpdate($update) {
    if (!isset($update['message']) && !isset($update['callback_query'])) {
        return;
    }
    
    $users = loadUsers();
    
    if (isset($update['message'])) {
        $message = $update['message'];
        $chat_id = $message['chat']['id'];
        $text = $message['text'] ?? '';
        
        // Initialize user if not exists
        if (!isset($users[$chat_id])) {
            $users[$chat_id] = [
                'balance' => 0,
                'last_earn' => 0,
                'referrals' => 0,
                'ref_code' => substr(md5($chat_id . time()), 0, 8),
                'referred_by' => null
            ];
            
            // Check for referral code in start command
            if (strpos($text, '/start ') === 0) {
                $ref_code = substr($text, 7);
                foreach ($users as $id => $user) {
                    if ($user['ref_code'] === $ref_code && $id != $chat_id) {
                        $users[$id]['referrals']++;
                        $users[$id]['balance'] += 50;
                        $users[$chat_id]['referred_by'] = $id;
                        sendMessage($id, "🎉 New referral! You earned 50 points!");
                        break;
                    }
                }
            }
            
            saveUsers($users);
            sendMessage($chat_id, "👋 Welcome to the bot! Use the buttons below to earn points.", getMainKeyboard());
            return;
        }
        
        // Handle commands
        switch ($text) {
            case '/start':
                sendMessage($chat_id, "👋 Welcome back! Your balance: {$users[$chat_id]['balance']} points.", getMainKeyboard());
                break;
                
            case '💰 Earn':
                $time_diff = time() - $users[$chat_id]['last_earn'];
                if ($time_diff < 60) {
                    $remaining = 60 - $time_diff;
                    $msg = "⏳ Please wait $remaining seconds before earning again!";
                } else {
                    $earn = 10;
                    $users[$chat_id]['balance'] += $earn;
                    $users[$chat_id]['last_earn'] = time();
                    $msg = "✅ You earned $earn points!\nNew balance: {$users[$chat_id]['balance']}";
                }
                sendMessage($chat_id, $msg, getMainKeyboard());
                break;
                
            case '💳 Balance':
                $msg = "💳 Your Balance\nPoints: {$users[$chat_id]['balance']}\nReferrals: {$users[$chat_id]['referrals']}";
                sendMessage($chat_id, $msg, getMainKeyboard());
                break;
                
            case '🏆 Leaderboard':
                $sorted = array_column($users, 'balance');
                arsort($sorted);
                $top = array_slice($sorted, 0, 5, true);
                $msg = "🏆 Top Earners\n";
                $i = 1;
                foreach ($top as $id => $bal) {
                    $msg .= "$i. User $id: $bal points\n";
                    $i++;
                }
                sendMessage($chat_id, $msg, getMainKeyboard());
                break;
                
            case '👥 Referrals':
                $msg = "👥 Referral System\nYour code: <b>{$users[$chat_id]['ref_code']}</b>\nReferrals: {$users[$chat_id]['referrals']}\nInvite link: t.me/" . BOT_TOKEN . "?start={$users[$chat_id]['ref_code']}\n50 points per referral!";
                sendMessage($chat_id, $msg, getMainKeyboard());
                break;
                
            case '🏧 Withdraw':
                $min = 100;
                if ($users[$chat_id]['balance'] < $min) {
                    $msg = "🏧 Withdrawal\nMinimum: $min points\nYour balance: {$users[$chat_id]['balance']}\nNeed " . ($min - $users[$chat_id]['balance']) . " more points!";
                } else {
                    $amount = $users[$chat_id]['balance'];
                    $users[$chat_id]['balance'] = 0;
                    $msg = "🏧 Withdrawal of $amount points requested!\nOur team will process it soon.";
                }
                sendMessage($chat_id, $msg, getMainKeyboard());
                break;
                
            case '❓ Help':
                $msg = "❓ Help\n💰 Earn: Get 10 points/min\n👥 Refer: 50 points/ref\n🏧 Withdraw: Min 100 points\nUse buttons below to navigate!";
                sendMessage($chat_id, $msg, getMainKeyboard());
                break;
        }
        
        saveUsers($users);
    }
}

// Handle different routes
$request_uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $request_uri === '/webhook.php') {
    // Webhook endpoint for Telegram
    $update = json_decode(file_get_contents('php://input'), true);
    processUpdate($update);
    http_response_code(200);
    echo 'OK';
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // Admin/health check endpoints
    switch ($request_uri) {
        case '/':
            echo "<h1>🤖 Telegram Bot is Running</h1>";
            echo "<p>Bot is active and ready to receive updates via webhook.</p>";
            echo "<p>Total users: " . count(loadUsers()) . "</p>";
            echo "<p><a href='/setwebhook'>Set Webhook</a> | <a href='/deletewebhook'>Delete Webhook</a></p>";
            break;
            
        case '/setwebhook':
            if ($webhook_url) {
                if (setWebhook($webhook_url)) {
                    echo "<h1>✅ Webhook Set Successfully</h1>";
                } else {
                    echo "<h1>❌ Failed to Set Webhook</h1>";
                }
            } else {
                echo "<h1>⚠️ WEBHOOK_URL environment variable not set</h1>";
            }
            break;
            
        case '/deletewebhook':
            if (deleteWebhook()) {
                echo "<h1>✅ Webhook Deleted Successfully</h1>";
            } else {
                echo "<h1>❌ Failed to Delete Webhook</h1>";
            }
            break;
            
        case '/health':
            http_response_code(200);
            echo json_encode(['status' => 'ok', 'timestamp' => time()]);
            break;
            
        default:
            http_response_code(404);
            echo "404 Not Found";
    }
}
?>