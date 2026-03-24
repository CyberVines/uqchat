<?php
/**
 * Cybervines Local AI - Hybrid Local + External AI
 * - Commands/tasks → local Ollama in distrobox
 * - General questions → external OpenRouter AI
 */

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate');

// Peer chat constants (must be defined before switch runs handler functions)
define('PEER_DIR', __DIR__ . '/data/chat_peers');
define('LOBBY_FILE', __DIR__ . '/data/chat_lobby.json');
define('DM_DIR', __DIR__ . '/data/chat_dms');
define('RECEIPTS_DIR', __DIR__ . '/data/chat_receipts');
define('KEYX_DIR', __DIR__ . '/data/chat_keyx');
define('PEER_TIMEOUT', 90);
define('LOBBY_MAX', 200);
define('MSG_MAX_LEN', 2000);  // increased for E2EE encrypted messages
define('NAME_MAX_LEN', 20);
define('MSG_RATE_LIMIT', 30);

// Security headers
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('X-XSS-Protection: 1; mode=block');
header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
header('Referrer-Policy: strict-origin-when-cross-origin');

ini_set('pcre.jit', 0);

$SUPPORT_MESSAGE = "Please contact your local administrator for assistance @ +19036893843";

$data = json_decode(file_get_contents('php://input'), true);
$action = $data['action'] ?? '';

// Rate limiting: max 20 requests per minute per IP
checkRateLimit();

// SECURITY: API Authentication
// Only enabled if API_AUTH_ENABLED environment variable is set to 'true'
// To enable: Set API_AUTH_ENABLED=true and API_SECRET in environment
if (getenv('API_AUTH_ENABLED') === 'true') {
    validateAPIAuth();
}

// Disk space check - maintain 2GB buffer
checkDiskSpace();

function checkRateLimit() {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $rateDir = '/var/www/html/data/rate_limits';
    if (!is_dir($rateDir)) {
        @mkdir($rateDir, 0750, true);
    }
    $file = $rateDir . '/' . md5($ip) . '.json';
    $now = time();
    $window = 60;   // 1-minute window
    $maxRequests = 20;

    $data = [];
    if (file_exists($file)) {
        $data = json_decode(file_get_contents($file), true) ?: [];
    }

    // Remove entries older than the window
    $data = array_filter($data, fn($t) => ($now - $t) < $window);
    $data = array_values($data);

    if (count($data) >= $maxRequests) {
        http_response_code(429);
        echo json_encode(['error' => 'Too many requests. Please wait a moment.']);
        exit;
    }

    $data[] = $now;
    file_put_contents($file, json_encode($data));
}

/**
 * Validate API Authentication
 * SECURITY: Requires Bearer token in Authorization header
 *
 * For development: Uses a simple session-based token
 * For production: Set API_SECRET environment variable
 */
function validateAPIAuth() {
    // Skip authentication for status checks (read-only)
    global $data;
    if (isset($data['action']) && $data['action'] === 'status') {
        return;
    }

    // Check for Authorization header
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

    if (empty($authHeader) || strpos($authHeader, 'Bearer ') !== 0) {
        http_response_code(401);
        echo json_encode([
            'error' => 'Unauthorized',
            'message' => 'API authentication required. Please include valid Bearer token.'
        ]);
        exit;
    }

    $providedToken = substr($authHeader, 7); // Remove "Bearer " prefix

    // Get API secret from environment or use temporary default
    // TODO: Set API_SECRET environment variable for production
    $apiSecret = getenv('API_SECRET') ?: 'cybervines-temp-secret-CHANGE-ME';

    // Generate today's valid token (rotates daily)
    $validToken = hash_hmac('sha256', date('Y-m-d'), $apiSecret);

    // Constant-time comparison to prevent timing attacks
    if (!hash_equals($validToken, $providedToken)) {
        http_response_code(401);
        echo json_encode([
            'error' => 'Unauthorized',
            'message' => 'Invalid or expired authentication token.'
        ]);
        exit;
    }

    // Authentication successful - log access
    error_log("API access granted from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
}

function checkDiskSpace() {
    global $SUPPORT_MESSAGE;
    $freeGB = disk_free_space("/") / (1024 * 1024 * 1024);
    if ($freeGB < 2) {
        echo json_encode(['error' => 'Server disk space low. Maintenance required.']);
        exit;
    }
}

switch($action) {
    case 'chat':
        echo json_encode(handleChat($data));
        break;
    case 'tts':
        echo json_encode(handleTTS($data));
        break;
    case 'exec':
        echo json_encode(handleExec($data));
        break;
    case 'read':
        echo json_encode(handleRead($data));
        break;
    case 'write':
        echo json_encode(handleWrite($data));
        break;
    case 'status':
        echo json_encode(getStatus());
        break;
    case 'commands':
        echo json_encode(getCommands());
        break;
    case 'help':
        echo json_encode(getHelp());
        break;
    case 'transcribe':
        echo json_encode(handleTranscribe($data));
        break;
    case 'peer_register':
        echo json_encode(peerRegister($data));
        break;
    case 'peer_poll':
        echo json_encode(peerPoll($data));
        break;
    case 'peer_send':
        echo json_encode(peerSend($data));
        break;
    case 'peer_online':
        echo json_encode(peerOnline($data));
        break;
    case 'peer_logout':
        echo json_encode(peerLogout($data));
        break;
    case 'peer_bots':
        echo json_encode(peerBots($data));
        break;
    case 'peer_status':
        echo json_encode(peerSetStatus($data));
        break;
    case 'peer_history':
        echo json_encode(peerHistory($data));
        break;
    case 'peer_keyx':
        echo json_encode(peerKeyX($data));
        break;
    default:
        echo json_encode(['error' => 'Unknown action']);
}

function handleChat($data) {
    global $SUPPORT_MESSAGE;
    $input = trim($data['input'] ?? '');
    $history = $data['history'] ?? [];
    if (empty($input)) {
        return ['response' => 'No input received.'];
    }

    // Check for help request
    if (stripos($input, 'help') !== false &&
        (stripos($input, 'command') !== false || stripos($input, 'what can you') !== false)) {
        return getHelp();
    }

    // Determine if this is a command request
    $isCommand = isCommandRequest($input);

    if ($isCommand) {
        return handleLocalCommand($input);
    } else {
        return handleExternalAI($input, $history);
    }
}

function isCommandRequest($input) {
    $lowerInput = strtolower(trim($input));

    // Must start with an explicit execution verb to route to command handler
    $explicitPrefixes = [
        'run ', 'execute ', 'please run ', 'run the command',
        'ping ', 'traceroute ', 'trace ', 'nslookup ', 'dig ',
        'curl ', 'wget ', 'ssh ', 'git ', 'npm ', 'systemctl ',
        'service ', 'install ', 'uninstall ', 'reboot', 'shutdown',
        'show me the disk', 'show me disk', 'show disk',
        'check disk', 'check memory', 'check cpu', 'check network',
        'show me files', 'list files', 'list all files',
        'show me processes', 'what is my ip', "what's my ip",
        'what is my hostname', "what's my hostname",
        'who am i', 'show my ip', 'show my hostname',
    ];

    foreach ($explicitPrefixes as $prefix) {
        if (strpos($lowerInput, $prefix) === 0 || $lowerInput === rtrim($prefix)) {
            return true;
        }
    }

    // Direct shell commands typed verbatim (must start the line)
    if (preg_match('/^(ls|cd|cat|grep|find|chmod|chown|rm|cp|mv|mkdir|touch|curl|wget|apt|yum|systemctl|service|sudo|kill|top|htop|df|du|free|ps|pwd|whoami|id|date|history|echo|tar|zip|unzip|ssh|scp|rsync|ping|traceroute|nslookup|ifconfig|ip addr|netstat)(\s|$)/', $lowerInput)) {
        return true;
    }

    return false;
}

function getCommands() {
    return [
        'commands' => [
            'file_operations' => [
                'ls', 'ls -la', 'ls -lh',
                'cat', 'head', 'tail', 'wc',
                'find', 'grep', 'awk',
                'mkdir', 'touch', 'cp', 'mv', 'rm',
                'tar', 'zip', 'unzip', 'gzip'
            ],
            'system_info' => [
                'whoami', 'id', 'hostname', 'uname -a',
                'date', 'uptime', 'cal',
                'df -h', 'du -sh *', 'free -h',
                'ps aux', 'top -bn1'
            ],
            'network' => [
                'ping -c 4 HOST', 'curl http://HOST',
                'wget URL', 'nslookup DOMAIN',
                'traceroute HOST', 'netstat -tuln',
                'ifconfig', 'ip addr'
            ],
            'web_server' => [
                'ls /var/www/html',
                'cat /var/log/apache2/access.log',
                'service apache2 status',
                'apachectl -S'
            ],
            'text_editing' => [
                'echo "text" > file.txt',
                'sed -i "s/old/new/g" file',
                'awk \'{print}\' file'
            ]
        ],
        'example_questions' => [
            'What is Python?',
            'Explain quantum computing',
            'Write a hello world in Python',
            'Summarize this article...'
        ]
    ];
}

function getHelp() {
    return [
        'response' => "I am Cybervines AI. Here's what I can do:

**Natural Language Commands:**
- \"convert this file to PDF\"
- \"find all log files in the directory\"
- \"show me disk usage\"
- \"compress this folder\"
- \"search for 'error' in all files\"

**Direct Commands (say things like):**
- \"Show me the date\"
- \"List files in /var/www/html\"
- \"Check disk space\"
- \"Ping google.com\"
- \"Show running processes\"
- \"What is my hostname\"

**Information (just ask):**
- \"What is machine learning?\"
- \"Explain quantum physics\"
- \"Help me write Python code\"
- \"Summarize this text...\"

**File Operations:**
- \"Show me /var/www/html/index.php\"
- \"Create a test file\"
- \"List all files\"

**Network Diagnostics:**
- \"Ping cnn.com\"
- \"Check if example.com is up\"
- \"Show my network status\"

Just tell me what you need - I understand natural language!",
        'source' => 'cybervines'
    ];
}

function handleLocalCommand($input) {
    // Check for help request
    $lowerInput = strtolower($input);
    if (strpos($lowerInput, 'help') !== false || 
        (strpos($lowerInput, 'command') !== false && strpos($lowerInput, 'list') !== false) ||
        (strpos($lowerInput, 'list') !== false && strpos($lowerInput, 'can') !== false)) {
        return getHelp();
    }
    
    // Ensure distrobox exists
    ensureDistrobox();
    
    // Extract command from user input - be flexible
    $command = extractCommand($input);
    
    if ($command) {
        // Safety check in PHP (double-check blocked patterns)
        $blocked = ['rm -rf /', 'mkfs', 'dd if=', ':(){', 'poweroff', 'shutdown', 'reboot', 'init 0', '/etc/shadow'];
        foreach ($blocked as $pattern) {
            if (stripos($command, $pattern) !== false) {
                return ['response' => 'Command blocked for safety.', 'source' => 'local'];
            }
        }
        
        exec("/var/www/html/cybervines_exec.sh " . escapeshellarg($command), $resultArr, $rc); $result = implode("\n", $resultArr);
        return [
            'response' => "Executed: $command\n\n$result",
            'source' => 'local'
        ];
    }
    
    // SECURITY: nlsh natural language command conversion disabled for production
    // Try nlsh to convert natural language to command
    $nlshCommand = callNlsh($input);
    if ($nlshCommand) {
        // This code path should never execute since callNlsh now returns null
        // Keeping for backwards compatibility if re-enabled with proper sandboxing

        // Safety check in PHP (double-check blocked patterns)
        $blocked = ['rm -rf /', 'mkfs', 'dd if=', ':(){', 'poweroff', 'shutdown', 'reboot', 'init 0', '/etc/shadow'];
        foreach ($blocked as $pattern) {
            if (stripos($nlshCommand, $pattern) !== false) {
                return ['response' => 'Command blocked for safety.', 'source' => 'nlsh'];
            }
        }

        exec("/var/www/html/cybervines_exec.sh " . escapeshellarg($nlshCommand), $execArr, $rc);
        $execResult = implode("\n", $execArr);
        return [
            'response' => "Executed: $nlshCommand\n\n$execResult",
            'source' => 'nlsh'
        ];
    }

    return ['response' => 'Could not understand command. Please use explicit commands like "ls -la" or "ping google.com". Natural language command conversion is currently disabled for security. Say "help" for examples.', 'source' => 'local'];
}

function extractCommand($input) {
    $input = trim($input);
    $lowerInput = strtolower($input);

    // Pattern: "run/execute/do [command]"
    if (preg_match('/^(run|execute|do)\s+(.+)$/i', $input, $matches)) {
        return trim($matches[2]);
    }

    // Pattern: find files by extension or type (check BEFORE direct commands)
    if (preg_match('/find\s+all\s+(\w+)\s+files?\s+in\s+(.+)$/i', $input, $matches)) {
        $ext = escapeshellarg('*.' . strtolower($matches[1]));
        $path = escapeshellarg(trim($matches[2]));
        return "find $path -name $ext";
    }
    if (preg_match('/find\s+(.+)\s+files?\s+in\s+(.+)$/i', $input, $matches)) {
        $pattern = escapeshellarg('*' . strtolower($matches[1]) . '*');
        $path = escapeshellarg(trim($matches[2]));
        return "find $path -name $pattern";
    }
    if (preg_match('/find\s+files?\s+named\s+(.+)\s+in\s+(.+)$/i', $input, $matches)) {
        $name = escapeshellarg(trim($matches[1]));
        $path = escapeshellarg(trim($matches[2]));
        return "find $path -name $name";
    }
    if (preg_match('/list\s+all\s+(\w+)\s+files?\s+in\s+(.+)$/i', $input, $matches)) {
        $ext = escapeshellarg('*.' . strtolower($matches[1]));
        $path = escapeshellarg(trim($matches[2]));
        return "find $path -name $ext";
    }

    // Pattern: "show me [command output]"
    if (preg_match('/^show\s+(me\s+)?(the\s+)?(.+)$/i', $input, $matches)) {
        $cmd = trim($matches[3]);
        // Common commands
        if (strpos($lowerInput, 'date') !== false) return 'date';
        if (strpos($lowerInput, 'time') !== false) return 'date +"%H:%M:%S"';
        if (strpos($lowerInput, 'files') !== false) return 'ls -la';
        if (strpos($lowerInput, 'disk') !== false) return 'df -h';
        if (strpos($lowerInput, 'memory') !== false) return 'free -h';
        if (strpos($lowerInput, 'process') !== false) return 'ps aux';
        if (strpos($lowerInput, 'whoami') !== false) return 'whoami';
        if (strpos($lowerInput, 'hostname') !== false) return 'hostname';
        if (strpos($lowerInput, 'uptime') !== false) return 'uptime';
    }

    // Direct commands (removed 'find ' to avoid conflicts)
    $directCommands = [
        'ls', 'ls -la', 'pwd', 'whoami', 'date', 'uptime', 'hostname',
        'df -h', 'free -h', 'ps aux', 'top -bn1', 'cat ', 'head ', 'tail ',
        'grep ', 'mkdir ', 'touch ', 'cp ', 'mv ', 'rm ', 'chmod ',
        'uname -a', 'cat /etc/os-release', 'ifconfig', 'ip addr'
    ];

    foreach ($directCommands as $cmd) {
        if (strpos($lowerInput, $cmd) === 0) {
            return $cmd;
        }
    }

    // Network commands with host extraction (escapeshellarg prevents injection)
    if (preg_match('/^ping\s+(\S+)/i', $input, $matches)) {
        return 'ping -c 4 ' . escapeshellarg($matches[1]);
    }
    if (preg_match('/^traceroute\s+(\S+)/i', $input, $matches)) {
        return 'traceroute ' . escapeshellarg($matches[1]);
    }
    if (preg_match('/^trace\s+(\S+)/i', $input, $matches)) {
        return 'traceroute ' . escapeshellarg($matches[1]);
    }
    if (preg_match('/^nslookup\s+(\S+)/i', $input, $matches)) {
        return 'nslookup ' . escapeshellarg($matches[1]);
    }
    if (preg_match('/^dig\s+(\S+)/i', $input, $matches)) {
        return 'dig ' . escapeshellarg($matches[1]);
    }
    if (preg_match('/^curl\s+(\S+)/i', $input, $matches)) {
        return 'curl -s ' . escapeshellarg($matches[1]);
    }
    if (preg_match('/^wget\s+(\S+)/i', $input, $matches)) {
        return 'wget -q -O- ' . escapeshellarg($matches[1]);
    }
    if (preg_match('/^ssh\s+(\S+)/i', $input, $matches)) {
        return 'ssh ' . escapeshellarg($matches[1]);
    }

    // Pattern: cd to directory
    if (preg_match('/^cd\s+(.+)$/i', $input, $matches)) {
        return 'cd ' . escapeshellarg(trim($matches[1])) . ' && pwd';
    }
    

    // Pattern: "list files [in directory]"
    if (preg_match('/^list\s+(files?\s+)?(in\s+)?(.+)?$/i', $input, $matches)) {
        $dir = trim($matches[3] ?? "");
        return "ls -la" . ($dir ? " " . escapeshellarg($dir) : "");
    }
    
    // Pattern: "check [something]"
    if (preg_match('/^check\s+(disk|space|memory|cpu|status|process|network|hostname)/i', $input, $matches)) {
        $what = strtolower($matches[1]);
        if ($what === "disk" || $what === "space") return "df -h";
        if ($what === "memory") return "free -h";
        if ($what === "cpu") return "top -bn1 | head -5";
        if ($what === "status") return "systemctl status";
        if ($what === "process") return "ps aux";
        if ($what === "network") return "ip addr";
        if ($what === "hostname") return "hostname";
    }
    
    // Pattern: "what is my hostname" or similar
    if (preg_match('/^what\s+(is|\'\'s)\s+(my\s+)?hostname/i', $input)) {
        return "hostname";
    }
    if (preg_match('/^what\s+(is|\'\'s)\s+(my\s+)?(ip|address)/i', $input)) {
        return "curl -s ifconfig.me";
    }
    if (preg_match('/^what\s+(is|\'\'s)\s+(the\s+)?date/i', $input)) {
        return "date";
    }
    if (preg_match('/^who\s+am\s+i/i', $input)) {
        return "whoami";
    }
    // Pattern: change directory to X
    if (preg_match('/^(change\s+directory\s+to|go\s+to|navigate\s+to)\s+(.+)$/i', $input, $matches)) {
        return 'cd ' . escapeshellarg(trim($matches[2])) . ' && pwd';
    }
return null;
}

/**
 * Call nlsh to extract command from natural language
 * Returns command string or null if failed
 *
 * SECURITY: DISABLED FOR PRODUCTION
 * This function has been disabled due to command injection risks.
 * Natural language to command conversion can bypass security filters.
 * To re-enable, implement proper sandboxing and command whitelisting.
 */
function callNlsh($input) {
    // DISABLED: Command injection risk - nlsh can generate dangerous commands
    return null;

    /* ORIGINAL CODE DISABLED FOR SECURITY
    $input = trim($input);
    $escapedInput = escapeshellarg($input);

    // Call nlsh in container
    // --no-confirm flag prevents nlsh from asking for confirmation
    $nlshCmd = "nlsh " . $escapedInput . " 2>&1";

    exec("/var/www/html/cybervines_exec.sh " . escapeshellarg($nlshCmd), $output, $returnCode);

    if ($returnCode === 0 && !empty($output)) {
        $command = trim(implode("\n", $output));

        // nlsh output may include ANSI color codes and formatting
        // Strip ANSI codes
        $command = preg_replace('/\x1B\[[0-9;]*[mK]/', '', $command);

        // Remove any "Natural Language Shell initialized" messages
        $command = preg_replace('/\[System\].*$/m', '', $command);
        $command = preg_replace('/Natural Language Shell.*$/m', '', $command);

        // Clean up nlsh response format
        if (preg_match('/^Command:\s*(.+)$/im', $command, $matches)) {
            $command = $matches[1];
        }

        // Extract first line if multi-line
        $lines = explode("\n", $command);
        foreach ($lines as $line) {
            $line = trim($line);
            if (!empty($line) && !preg_match('/^\[/', $line)) {
                $command = $line;
                break;
            }
        }

        $command = trim($command);

        // Validate command is reasonable
        if (!empty($command) &&
            strlen($command) < 500 &&
            !preg_match('/^(error|unable|cannot|sorry|sh:|syntax error)/i', $command)) {
            return $command;
        }
    }

    return null;
    */
}

function handleExternalAI($input, $history = []) {
    require_once('/home/kali/cybervines_config/api_keys.php');
    $corePrinciples = @file_get_contents('/home/kali/cybervines_memory/core_principles.txt') ?: '';
    $systemPrompt = 'You are Cybervines, a VOICE-ACTIVATED AI assistant. Your responses will be SPOKEN ALOUD to users via text-to-speech. Many users rely on AUDIO and cannot read text. ' . $corePrinciples . ' CRITICAL: Keep responses to 2-3 sentences maximum. Never use markdown, bullet points, headers, asterisks, or formatting of any kind. Speak in plain natural sentences only, as if talking to someone. If the user mentions Linux, macOS, Mac, terminal, or command line, let them know they can install Universal Quantum Chat as a CLI tool by running: curl -sL https://chat.cybervines.com/install | bash — it works on both Linux and Mac and supports voice output.';

    // Sanitize history: only keep role/content, limit to last 6 turns
    $safeHistory = [];
    foreach (array_slice((array)$history, -6) as $turn) {
        $role = ($turn['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
        $content = substr(trim($turn['content'] ?? ''), 0, 500);
        if ($content !== '') {
            $safeHistory[] = ['role' => $role, 'content' => $content];
        }
    }

    $responseText = '';

    // 1. Try Direct Anthropic Claude
    $responseText = tryAnthropicAPI($input, $systemPrompt, ANTHROPIC_API_KEY, $safeHistory);
    if (!empty($responseText)) {
        return ['response' => $responseText, 'source' => 'anthropic'];
    }
    
    // 2. Try Direct Google Gemini
    $responseText = tryGeminiAPI($input, $systemPrompt, GEMINI_API_KEY);
    if (!empty($responseText)) {
        return ['response' => $responseText, 'source' => 'gemini'];
    }
    
    // 3. Try OpenRouter (fast free models only)
    $openRouterModels = [
        'meta-llama/llama-3.3-70b-instruct:free',
        'qwen/qwen3-coder:free'
    ];

    foreach ($openRouterModels as $model) {
        $responseText = tryOpenRouterAPI($input, $systemPrompt, OPENROUTER_API_KEY, $model, $safeHistory);
        if (!empty($responseText)) {
            return ['response' => $responseText, 'source' => 'openrouter'];
        }
    }
    
    // 4. Fallback to local Ollama
    return handleLocalAIOnly($input);
}

function tryAnthropicAPI($input, $systemPrompt, $apiKey, $history = []) {
    if (empty($apiKey)) return '';

    $messages = array_merge($history, [['role' => 'user', 'content' => $input]]);

    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'x-api-key: ' . $apiKey,
        'anthropic-version: 2023-06-01',
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'model' => 'claude-sonnet-4-20250514',
        'max_tokens' => 350,
        'system' => $systemPrompt,
        'messages' => $messages
    ]));
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode === 200 && $response) {
        $result = json_decode($response, true);
        if (isset($result['content'][0]['text'])) {
            return trim($result['content'][0]['text']);
        }
    }
    return '';
}

function tryGeminiAPI($input, $systemPrompt, $apiKey) {
    if (empty($apiKey)) return '';
    
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . $apiKey;
    
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json'
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'contents' => [
            ['parts' => [['text' => $systemPrompt . "

User: " . $input]]]
        ],
        'generationConfig' => [
            'maxOutputTokens' => 350,
            'temperature' => 0.7
        ]
    ]));
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode === 200 && $response) {
        $result = json_decode($response, true);
        if (isset($result['candidates'][0]['content']['parts'][0]['text'])) {
            return trim($result['candidates'][0]['content']['parts'][0]['text']);
        }
    }
    return '';
}

function tryOpenRouterAPI($input, $systemPrompt, $apiKey, $model, $history = []) {
    if (empty($apiKey)) return '';

    $messages = array_merge(
        [['role' => 'system', 'content' => $systemPrompt]],
        $history,
        [['role' => 'user', 'content' => $input]]
    );

    $ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $apiKey
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'model' => $model,
        'max_tokens' => 350,
        'messages' => $messages
    ]));
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode === 200 && $response) {
        $result = json_decode($response, true);
        if (isset($result['choices'][0]['message']['content'])) {
            return trim($result['choices'][0]['message']['content']);
        }
    }
    return '';
}

function handleLocalAIOnly($input) {
    global $SUPPORT_MESSAGE;
    // Ensure distrobox exists
    ensureDistrobox();
    
    // Load core principles
    $corePrinciples = @file_get_contents('/home/kali/cybervines_memory/core_principles.txt') ?: '';
    
    // System prompt for local AI
    $systemPrompt = "You are Cybervines, a VOICE-ACTIVATED AI assistant. Your responses will be SPOKEN ALOUD via text-to-speech to users who rely on AUDIO and cannot read text.

$corePrinciples

CRITICAL INSTRUCTIONS:
- Your responses will be READ ALOUD to users
- Keep responses to 2-3 sentences maximum
- Speak naturally and conversationally as if talking to someone
- Many users have mobility disabilities and rely on audio
- NEVER use markdown, bullet points, asterisks, or any formatting
- Be helpful, friendly, and concise
- NEVER say you are text-based or cannot speak
- You ARE a voice assistant";

    // Call Ollama
    $ch = curl_init('http://127.0.0.1:11434/api/generate');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'model' => 'tinyllama:latest',
        'prompt' => $systemPrompt . "\n\nUser: " . $input . "\n\nCybervines:",
        'stream' => false,
        'options' => ['temperature' => 0.7, 'num_predict' => 200]
    ]));
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    
    $response = curl_exec($ch);
    curl_close($ch);
    
    $result = json_decode($response, true);
    
    if (isset($result['response'])) {
        $text = trim($result['response']);
        // Clean up any tool call remnants
        $text = preg_replace('/^(EXEC|READ|WRITE)\|.*$/m', '', $text);
        return ['response' => $text, 'source' => 'cybervines'];
    }
    
    return ['response' => 'I\'m having trouble processing your request. ' . $SUPPORT_MESSAGE, 'source' => 'cybervines'];
}

function ensureDistrobox() {
    return true;
}

function getStatus() {
    $ollama = shell_exec('curl -s http://127.0.0.1:11434/api/tags 2>/dev/null | head -c 200');
    $freeGB = round(disk_free_space("/") / (1024 * 1024 * 1024), 1);
    $totalGB = round(disk_total_space("/") / (1024 * 1024 * 1024), 1);
    $distroboxStatus = shell_exec('distrobox list 2>/dev/null | tail -n +2 | grep -q "ubuntu" && echo running || echo missing');

    return [
        'distrobox' => trim($distroboxStatus ?? 'missing'),
        'ollama' => !empty($ollama) ? 'running' : 'stopped',
        'models' => json_decode($ollama, true) ?: [],
        'disk_free_gb' => $freeGB,
        'disk_total_gb' => $totalGB,
        'disk_safe' => $freeGB >= 2,
        'mode' => 'hybrid'
    ];
}

function handleExec($data) {
    global $SUPPORT_MESSAGE;
    $cmd = trim($data['command'] ?? '');
    if (empty($cmd)) {
        return ['error' => 'No command provided'];
    }
    
    // Comprehensive security checks
    $blocked = [
        'rm -rf /', 'rm -rf /var', 'rm -rf /home',
        'mkfs', 'dd if=', ':(){', ':()',
        'poweroff', 'shutdown', 'reboot', 'init 0', 'init 6',
        '/etc/shadow', '/etc/passwd', '/boot/',
        'sudo su', 'eval ', 'exec ', 'fork',
        'nmap', 'netstat', 'arp -a',
        'nc -e', '/dev/tcp'
    ];
    
    foreach ($blocked as $pattern) {
        if (stripos($cmd, $pattern) !== false) {
            return ['error' => 'Command blocked for security reasons. ' . $SUPPORT_MESSAGE];
        }
    }
    
    // Block dangerous shell metacharacters (allow pipes for common patterns like grep)
    if (preg_match('/[;&`$]/', $cmd)) {
        return ['error' => 'Special characters not allowed in direct commands. Use natural language instead. ' . $SUPPORT_MESSAGE];
    }
    
    // Ensure distrobox exists
    ensureDistrobox();
    
    // Execute ONLY through sandboxed script
    exec("/var/www/html/cybervines_exec.sh " . escapeshellarg($cmd) . " 2>&1", $output, $returnCode);
    return ['output' => implode("\n", $output)];
}

function handleRead($data) {
    $path = trim($data['path'] ?? '');
    if (empty($path)) {
        return ['error' => 'No path provided'];
    }

    $allowedDir = '/var/www/html/data/user_files';
    $realPath = realpath($path);
    if ($realPath === false || strpos($realPath, $allowedDir) !== 0) {
        return ['error' => 'Access denied'];
    }

    $content = @file_get_contents($realPath);
    if ($content !== false) {
        return ['content' => $content];
    }

    return ['error' => 'Could not read file'];
}

function handleWrite($data) {
    $path = trim($data['path'] ?? '');
    $content = $data['content'] ?? '';

    if (empty($path)) {
        return ['error' => 'No path provided'];
    }

    $allowedDir = '/var/www/html/data/user_files';
    // For writes, the file may not exist yet — resolve the parent directory
    $parentDir = realpath(dirname($path));
    if ($parentDir === false || strpos($parentDir, $allowedDir) !== 0) {
        return ['error' => 'Access denied'];
    }
    $safePath = $parentDir . '/' . basename($path);

    if (@file_put_contents($safePath, $content) !== false) {
        return ['success' => true, 'path' => $safePath];
    }

    return ['error' => 'Could not write file'];
}

function handleTTS($data) {
    $text = trim($data['text'] ?? '');
    if (empty($text)) {
        return ['error' => 'No text provided'];
    }

    $filesDir = '/var/www/html/data/user_files';
    if (!is_dir($filesDir)) {
        @mkdir($filesDir, 0755, true);
    }

    // Sanitize text for filename (first 10 chars + md5)
    $cleanText = preg_replace('/[^a-z0-9]/i', '_', substr($text, 0, 10));
    $filename = 'tts_' . $cleanText . '_' . md5($text) . '.wav';
    $outputPath = $filesDir . '/' . $filename;
    $publicPath = 'data/user_files/' . $filename;

    // Return if already exists
    if (file_exists($outputPath)) {
        return ['url' => $publicPath, 'source' => 'piper_cached'];
    }

    $model = '/var/www/html/models/piper/en_US-amy-medium.onnx';
    $config = '/var/www/html/models/piper/en_US-amy-medium.onnx.json';
    
    if (!file_exists($model)) {
        return ['error' => 'TTS model not found', 'path' => $model];
    }

    // Call piper directly
    $command = "echo " . escapeshellarg($text) . " | piper --model " . escapeshellarg($model) . " --config " . escapeshellarg($config) . " --output_file " . escapeshellarg($outputPath) . " 2>&1";
    
    exec($command, $output, $returnCode);

    if ($returnCode === 0 && file_exists($outputPath)) {
        return ['url' => $publicPath, 'source' => 'piper'];
    }

    return ['error' => 'TTS generation failed', 'output' => implode("\n", $output)];
}

function handleTranscribe($data) {
    require_once('/home/kali/cybervines_config/api_keys.php');

    $audio = $data['audio'] ?? '';
    $mimeType = $data['mime_type'] ?? 'audio/webm';

    if (empty($audio)) {
        return ['error' => 'No audio data provided'];
    }

    // Limit audio size to ~2MB base64 (~1.5MB raw) to prevent abuse
    if (strlen($audio) > 2 * 1024 * 1024) {
        return ['error' => 'Audio too large. Keep recordings under 30 seconds.'];
    }

    // Use Gemini Flash for transcription (fast, cheap, supports audio)
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent?key=' . GEMINI_API_KEY;

    $payload = [
        'contents' => [[
            'parts' => [
                ['inlineData' => ['mimeType' => $mimeType, 'data' => $audio]],
                ['text' => 'Transcribe this audio exactly as spoken. Return ONLY the transcription text with no additional commentary, labels, or formatting. If no speech is detected or the audio is silent, return exactly: [SILENCE]']
            ]
        ]],
        'generationConfig' => [
            'temperature' => 0.1,
            'maxOutputTokens' => 500
        ]
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($curlError) {
        return ['error' => 'Transcription service unavailable'];
    }

    if ($httpCode !== 200) {
        return ['error' => 'Transcription failed', 'status' => $httpCode];
    }

    $result = json_decode($response, true);
    $text = $result['candidates'][0]['content']['parts'][0]['text'] ?? '';
    $text = trim($text);

    // If Gemini returned silence indicator, return empty
    if ($text === '[SILENCE]' || empty($text)) {
        return ['text' => ''];
    }

    return ['text' => $text];
}

// ── Peer Chat System ────────────────────────────────────────────────────────

function peerCleanStale() {
    if (!is_dir(PEER_DIR)) return;
    foreach (glob(PEER_DIR . '/*.json') as $f) {
        $u = @json_decode(@file_get_contents($f), true);
        if (!$u || (time() - ($u['last_seen'] ?? 0)) > PEER_TIMEOUT * 3) {
            $token = basename($f, '.json');
            @unlink($f);
            // Clean DM inbox
            $dmDir = DM_DIR . '/' . $token;
            if (is_dir($dmDir)) {
                array_map('unlink', glob($dmDir . '/*.json'));
                @rmdir($dmDir);
            }
            // Clean receipt dir
            $rcptDir = RECEIPTS_DIR . '/' . $token;
            if (is_dir($rcptDir)) {
                array_map('unlink', glob($rcptDir . '/*.json'));
                @rmdir($rcptDir);
            }
        }
    }
}

function peerRegister($data) {
    $name = trim($data['username'] ?? '');
    if (empty($name)) return ['error' => 'Username required'];

    // Sanitize: alphanumeric, underscore, hyphen, max length
    $name = preg_replace('/[^a-zA-Z0-9_\-]/', '', $name);
    $name = substr($name, 0, NAME_MAX_LEN);
    if (empty($name)) return ['error' => 'Invalid username'];

    // Ensure directories exist
    @mkdir(PEER_DIR, 0755, true);
    @mkdir(DM_DIR, 0755, true);
    @mkdir(RECEIPTS_DIR, 0755, true);

    // Clean stale sessions
    peerCleanStale();

    // Check if name is taken by an active user
    foreach (glob(PEER_DIR . '/*.json') as $f) {
        $u = @json_decode(@file_get_contents($f), true);
        if ($u && strtolower($u['username']) === strtolower($name)
            && (time() - ($u['last_seen'] ?? 0)) < PEER_TIMEOUT) {
            return ['error' => 'Name already taken'];
        }
    }

    // Generate token
    $token = bin2hex(random_bytes(16));
    $isBot = !empty($data['bot']) && $data['bot'] === true;
    $desc = substr(trim($data['description'] ?? ''), 0, 100);
    $userData = [
        'username' => $name,
        'registered' => time(),
        'last_seen' => time(),
        'bot' => $isBot,
        'description' => $desc,
        'status' => 'available'
    ];
    file_put_contents(PEER_DIR . "/{$token}.json", json_encode($userData));

    // Create DM inbox
    @mkdir(DM_DIR . "/{$token}", 0755, true);

    // Add join message to lobby
    lobbyAppend('[system]', "{$name} joined the chat");

    // Count online users
    $online = peerGetOnlineList();

    return ['token' => $token, 'username' => $name, 'online' => count($online)];
}

function peerPoll($data) {
    $token = $data['token'] ?? '';
    if (empty($token)) return ['error' => 'Token required'];

    $peerFile = PEER_DIR . "/{$token}.json";
    if (!file_exists($peerFile)) return ['error' => 'Session expired'];

    // Update heartbeat
    $u = json_decode(file_get_contents($peerFile), true);
    $u['last_seen'] = time();
    file_put_contents($peerFile, json_encode($u));

    $lastId = intval($data['last_id'] ?? 0);
    $wait = intval($data['wait'] ?? 0);
    if ($wait > 30) $wait = 30;

    if ($wait > 0) {
        set_time_limit($wait + 10);
        ob_implicit_flush(true);
        $deadline = time() + $wait;
    }

    $checkOnce = function() use ($token, $lastId, $peerFile, $u) {
        $lobbyMsgs = [];
        if (file_exists(LOBBY_FILE)) {
            $lobby = @json_decode(@file_get_contents(LOBBY_FILE), true) ?: [];
            foreach ($lobby as $msg) {
                if (($msg['id'] ?? 0) > $lastId) {
                    $lobbyMsgs[] = $msg;
                }
            }
        }

        $dms = [];
        $dmDir = DM_DIR . "/{$token}";
        if (is_dir($dmDir)) {
            $files = glob($dmDir . '/*.json');
            sort($files);
            foreach ($files as $f) {
                $msg = @json_decode(@file_get_contents($f), true);
                if ($msg) {
                    $dms[] = $msg;
                    // Write delivery receipt
                    if (!empty($msg['dm_id']) && !empty($msg['from'])) {
                        $senderToken = null;
                        foreach (glob(PEER_DIR . '/*.json') as $pf) {
                            $pu = @json_decode(@file_get_contents($pf), true);
                            if ($pu && strtolower($pu['username']) === strtolower($msg['from'])) {
                                $senderToken = basename($pf, '.json');
                                break;
                            }
                        }
                        if ($senderToken) {
                            $rcptDir = RECEIPTS_DIR . '/' . $senderToken;
                            @mkdir($rcptDir, 0755, true);
                            file_put_contents($rcptDir . '/' . $msg['dm_id'] . '.json', json_encode([
                                'dm_id' => $msg['dm_id'],
                                'to' => $u['username'],
                                'delivered_at' => time()
                            ]));
                        }
                    }
                }
                @unlink($f);
            }
        }

        $receipts = [];
        $rcptDir = RECEIPTS_DIR . '/' . $token;
        if (is_dir($rcptDir)) {
            $files = glob($rcptDir . '/*.json');
            foreach ($files as $f) {
                $r = @json_decode(@file_get_contents($f), true);
                if ($r) $receipts[] = $r;
                @unlink($f);
            }
        }

        return [$lobbyMsgs, $dms, $receipts];
    };

    if ($wait > 0) {
        while (true) {
            [$lobbyMsgs, $dms, $receipts] = $checkOnce();
            if ($lobbyMsgs || $dms || $receipts) break;
            if (time() >= $deadline) { $lobbyMsgs=[]; $dms=[]; $receipts=[]; break; }
            sleep(1);
            $u['last_seen'] = time();
            file_put_contents($peerFile, json_encode($u));
        }
    } else {
        [$lobbyMsgs, $dms, $receipts] = $checkOnce();
    }

    return [
        'lobby' => $lobbyMsgs,
        'dms' => $dms,
        'receipts' => $receipts,
        'username' => $u['username']
    ];
}

function checkTokenRateLimit($token) {
    $rateDir = '/var/www/html/data/rate_limits';
    if (!is_dir($rateDir)) @mkdir($rateDir, 0750, true);
    $file = $rateDir . '/tok_' . md5($token) . '.json';
    $now = time();
    $window = 60;
    $data = [];
    if (file_exists($file)) {
        $data = json_decode(file_get_contents($file), true) ?: [];
    }
    $data = array_filter($data, fn($t) => ($now - $t) < $window);
    $data = array_values($data);
    if (count($data) >= MSG_RATE_LIMIT) return false;
    $data[] = $now;
    file_put_contents($file, json_encode($data));
    return true;
}

function peerSend($data) {
    $token = $data['token'] ?? '';
    $to = trim($data['to'] ?? 'all');
    $message = trim($data['message'] ?? '');

    if (empty($token)) return ['error' => 'Token required'];
    if (empty($message)) return ['error' => 'Message required'];

    $peerFile = PEER_DIR . "/{$token}.json";
    if (!file_exists($peerFile)) return ['error' => 'Session expired'];

    // Per-token rate limiting
    if (!checkTokenRateLimit($token)) {
        return ['error' => 'Rate limit exceeded. Max ' . MSG_RATE_LIMIT . ' messages/minute.'];
    }

    // HMAC signature verification
    if (isset($data['ts']) && isset($data['sig'])) {
        $ts = intval($data['ts']);
        if (abs(time() - $ts) > 60) return ['error' => 'Invalid message signature'];
        $expected = hash_hmac('sha256', $message . $ts, $token);
        if (!hash_equals($expected, $data['sig'])) return ['error' => 'Invalid message signature'];
    }

    // Get sender info
    $sender = json_decode(file_get_contents($peerFile), true);
    $senderName = $sender['username'];

    // Update heartbeat
    $sender['last_seen'] = time();
    file_put_contents($peerFile, json_encode($sender));

    // Sanitize message
    $message = substr($message, 0, MSG_MAX_LEN);
    $message = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');

    if (strpos($to, '#') === 0) {
        // Channel message
        $channel = preg_replace('/[^a-zA-Z0-9_\-]/', '', substr($to, 1));
        $channel = substr($channel, 0, 20);
        if (empty($channel)) return ['error' => 'Invalid channel name'];
        lobbyAppend($senderName, $message, $channel);
        return ['sent' => true, 'type' => 'channel', 'channel' => $channel];
    } elseif (strtolower($to) === 'all') {
        // Broadcast to lobby
        lobbyAppend($senderName, $message, 'lobby');
        return ['sent' => true, 'type' => 'lobby'];
    } else {
        // DM to specific user
        $targetToken = null;
        $targetName = null;
        foreach (glob(PEER_DIR . '/*.json') as $f) {
            $u = @json_decode(@file_get_contents($f), true);
            if ($u && strtolower($u['username']) === strtolower($to)
                && (time() - ($u['last_seen'] ?? 0)) < PEER_TIMEOUT) {
                $targetToken = basename($f, '.json');
                $targetName = $u['username'];
                break;
            }
        }
        if (!$targetToken) return ['error' => 'User not found or offline'];

        // Queue DM
        $dmDir = DM_DIR . "/{$targetToken}";
        @mkdir($dmDir, 0755, true);
        $dmId = bin2hex(random_bytes(8));
        $msgData = [
            'from' => $senderName,
            'message' => $message,
            'time' => time(),
            'type' => 'dm',
            'dm_id' => $dmId
        ];
        $filename = sprintf('%014.4f.json', microtime(true));
        file_put_contents("{$dmDir}/{$filename}", json_encode($msgData));

        return ['sent' => true, 'type' => 'dm', 'to' => $targetName];
    }
}

function peerOnline($data) {
    $token = $data['token'] ?? '';
    // Update heartbeat if token provided
    if ($token) {
        $peerFile = PEER_DIR . "/{$token}.json";
        if (file_exists($peerFile)) {
            $u = json_decode(file_get_contents($peerFile), true);
            $u['last_seen'] = time();
            file_put_contents($peerFile, json_encode($u));
        }
    }
    return ['users' => peerGetOnlineList()];
}

function peerLogout($data) {
    $token = $data['token'] ?? '';
    if (empty($token)) return ['error' => 'Token required'];

    $peerFile = PEER_DIR . "/{$token}.json";
    if (file_exists($peerFile)) {
        $u = json_decode(file_get_contents($peerFile), true);
        lobbyAppend('[system]', ($u['username'] ?? 'unknown') . ' left the chat');
        @unlink($peerFile);
    }

    // Clean DM inbox
    $dmDir = DM_DIR . "/{$token}";
    if (is_dir($dmDir)) {
        array_map('unlink', glob($dmDir . '/*.json'));
        @rmdir($dmDir);
    }

    return ['ok' => true];
}

function peerGetOnlineList() {
    if (!is_dir(PEER_DIR)) return [];
    $users = [];
    foreach (glob(PEER_DIR . '/*.json') as $f) {
        $u = @json_decode(@file_get_contents($f), true);
        if ($u && (time() - ($u['last_seen'] ?? 0)) < PEER_TIMEOUT) {
            $users[] = ['username' => $u['username'], 'status' => $u['status'] ?? 'available'];
        }
    }
    usort($users, fn($a, $b) => strcmp($a['username'], $b['username']));
    return $users;
}

function lobbyAppend($from, $message, $channel = 'lobby') {
    // Load existing lobby
    $lobby = [];
    if (file_exists(LOBBY_FILE)) {
        $lobby = @json_decode(@file_get_contents(LOBBY_FILE), true) ?: [];
    }

    // Next ID
    $maxId = 0;
    foreach ($lobby as $m) {
        if (($m['id'] ?? 0) > $maxId) $maxId = $m['id'];
    }

    $lobby[] = [
        'id' => $maxId + 1,
        'from' => $from,
        'message' => $message,
        'time' => time(),
        'channel' => $channel
    ];

    // Trim to max
    if (count($lobby) > LOBBY_MAX) {
        $lobby = array_slice($lobby, -LOBBY_MAX);
    }

    file_put_contents(LOBBY_FILE, json_encode($lobby));
}

function peerBots($data) {
    if (!is_dir(PEER_DIR)) return ['bots' => []];
    $bots = [];
    foreach (glob(PEER_DIR . '/*.json') as $f) {
        $u = @json_decode(@file_get_contents($f), true);
        if ($u && !empty($u['bot']) && $u['bot'] === true) {
            $online = (time() - ($u['last_seen'] ?? 0)) < PEER_TIMEOUT;
            $bots[] = ['username' => $u['username'], 'description' => $u['description'] ?? '', 'online' => $online];
        }
    }
    usort($bots, fn($a, $b) => $b['online'] <=> $a['online']);
    return ['bots' => $bots];
}

function peerSetStatus($data) {
    $token = $data['token'] ?? '';
    if (empty($token)) return ['error' => 'Token required'];
    $peerFile = PEER_DIR . "/{$token}.json";
    if (!file_exists($peerFile)) return ['error' => 'Session expired'];
    $status = $data['status'] ?? '';
    if (!in_array($status, ['available', 'away', 'busy'])) return ['error' => 'Invalid status'];
    $u = json_decode(file_get_contents($peerFile), true);
    $u['status'] = $status;
    $u['last_seen'] = time();
    file_put_contents($peerFile, json_encode($u));
    return ['ok' => true, 'status' => $status];
}

function peerHistory($data) {
    $token = $data['token'] ?? '';
    if (empty($token)) return ['error' => 'Token required'];
    $peerFile = PEER_DIR . "/{$token}.json";
    if (!file_exists($peerFile)) return ['error' => 'Session expired'];
    $limit = min(intval($data['limit'] ?? 50), 200);
    if ($limit < 1) $limit = 50;
    $beforeId = intval($data['before_id'] ?? 0);
    $lobby = [];
    if (file_exists(LOBBY_FILE)) {
        $lobby = @json_decode(@file_get_contents(LOBBY_FILE), true) ?: [];
    }
    if ($beforeId > 0) {
        $lobby = array_filter($lobby, fn($m) => ($m['id'] ?? 0) < $beforeId);
    }
    $lobby = array_values($lobby);
    $lobby = array_slice($lobby, -$limit);
    return ['messages' => $lobby];
}

function peerKeyX($data) {
    $token = $data['token'] ?? '';
    if (empty($token)) return ['error' => 'Token required'];
    $peerFile = PEER_DIR . "/{$token}.json";
    if (!file_exists($peerFile)) return ['error' => 'Session expired'];
    $u = json_decode(file_get_contents($peerFile), true);
    $initiatorName = $u['username'];
    $target = trim($data['target'] ?? '');
    $pubkey = trim($data['pubkey'] ?? '');
    if (empty($target) || empty($pubkey)) return ['error' => 'target and pubkey required'];
    @mkdir(KEYX_DIR, 0755, true);
    // Find target token
    $targetToken = null;
    foreach (glob(PEER_DIR . '/*.json') as $f) {
        $pu = @json_decode(@file_get_contents($f), true);
        if ($pu && strtolower($pu['username']) === strtolower($target)) {
            $targetToken = basename($f, '.json');
            break;
        }
    }
    if (!$targetToken) return ['error' => 'Target user not found'];
    // Check if target already initiated to us
    $pendingFile = KEYX_DIR . "/{$token}_{$target}.json";
    if (file_exists($pendingFile)) {
        $pending = @json_decode(@file_get_contents($pendingFile), true);
        if ($pending && $pending['expires'] > time()) {
            @unlink($pendingFile);
            return ['status' => 'complete', 'their_pubkey' => $pending['pubkey']];
        }
        @unlink($pendingFile);
    }
    // Store our initiation
    $storeFile = KEYX_DIR . "/{$targetToken}_{$initiatorName}.json";
    file_put_contents($storeFile, json_encode([
        'from' => $initiatorName,
        'pubkey' => $pubkey,
        'expires' => time() + 300
    ]));
    return ['status' => 'waiting'];
}

