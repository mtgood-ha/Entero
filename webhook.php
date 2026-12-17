<?php
header('Content-Type: application/json; charset=utf-8');
date_default_timezone_set('Asia/Kuala_Lumpur');

$rawInput = file_get_contents('php://input');
$request = json_decode($rawInput, true);

if (!$request || !isset($request['queryResult'])) {
    echo json_encode(["fulfillmentText" => "Entero webhook is active and waiting for Dialogflow."]);
    exit;
}

$kbFile = __DIR__ . '/kb_entero.json';
$kb = file_exists($kbFile) ? json_decode(file_get_contents($kbFile), true) : [];

$session = $request['session'] ?? '';
$queryResult = $request['queryResult'];
$intentName = $queryResult['intent']['displayName'] ?? '';
$parameters = $queryResult['parameters'] ?? [];
$outputContexts = $queryResult['outputContexts'] ?? [];
$userQuery = trim($queryResult['queryText'] ?? '');

function getContextParams(array $contexts, string $targetName): array {
    foreach ($contexts as $ctx) {
        if (isset($ctx['name']) && str_ends_with($ctx['name'], '/contexts/' . $targetName)) {
            return $ctx['parameters'] ?? [];
        }
    }
    return [];
}

function makeChips(array $labels): array {
    $options = [];
    foreach ($labels as $label) {
        $options[] = ["text" => $label];
    }
    return [
        "payload" => [
            "richContent" => [[
                [
                    "type" => "chips",
                    "options" => $options
                ]
            ]]
        ]
    ];
}

function sendResponse(string $text, array $chips = [], array $nextContexts = []): void {
    $messages = [
        ["text" => ["text" => [$text]]]
    ];
    if (!empty($chips)) {
        $messages[] = makeChips($chips);
    }
    $payload = [
        "fulfillmentText" => $text,
        "fulfillmentMessages" => $messages
    ];
    if (!empty($nextContexts)) {
        $payload["outputContexts"] = $nextContexts;
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

$levelCtx = getContextParams($outputContexts, 'ctx_user_level');
$userLevel = strtolower($levelCtx['level'] ?? 'moderate');

// 1. TIME-BASED GREETING + LEVEL PICKER
if ($intentName === 'Default Welcome Intent') {
    $hour = (int) date('G');
    if ($hour >= 5 && $hour < 12) $greeting = "Good morning";
    elseif ($hour >= 12 && $hour < 18) $greeting = "Good afternoon";
    elseif ($hour >= 18 && $hour < 22) $greeting = "Good evening";
    else $greeting = "Good night";

    $text = "$greeting! I'm Entero, your E. faecalis tutor (not medical advice). Pick your level:";
    sendResponse($text, ["Beginner", "Moderate", "High"]);
}

// 2. SET LEARNING LEVEL
elseif ($intentName === 'Set_Level') {
    $q = strtolower($userQuery);
    if (str_contains($q, 'beg') || str_contains($q, 'easy') || str_contains($q, 'basic')) {
        $level = 'beginner';
    } elseif (str_contains($q, 'high') || str_contains($q, 'adv') || str_contains($q, 'hard') || str_contains($q, 'pro')) {
        $level = 'high';
    } else {
        $level = 'moderate';
    }

    $nextContexts = [[
        "name" => "$session/contexts/ctx_user_level",
        "lifespanCount" => 50,
        "parameters" => ["level" => $level]
    ]];

    $text = "Level set to " . ucfirst($level) . "! What do you want to learn?";
    sendResponse($text, ["Stress tolerance", "Virulence & biofilms", "Clinical infections", "Quiz me"], $nextContexts);
}

// 3. CORE KNOWLEDGE MODULES (Short, Adaptive Replies)
elseif (in_array($intentName, ['Learn_Stress_Tolerance', 'Learn_Virulence', 'Learn_Clinical_Infections'], true)) {
    $topicMap = [
        'Learn_Stress_Tolerance'    => ['topic' => 'stress_tolerance',    'param' => 'subtopic_stress'],
        'Learn_Virulence'           => ['topic' => 'virulence_factors',   'param' => 'subtopic_virulence'],
        'Learn_Clinical_Infections' => ['topic' => 'clinical_infections', 'param' => 'subtopic_clinical']
    ];

    $topicKey = $topicMap[$intentName]['topic'];
    $paramName = $topicMap[$intentName]['param'];
    $subtopicKey = !empty($parameters[$paramName]) ? $parameters[$paramName] : 'default';
    if (!isset($kb['topics'][$topicKey][$subtopicKey])) $subtopicKey = 'default';

    $entry = $kb['topics'][$topicKey][$subtopicKey];
    $citation = $entry['citation'] ?? "";

    if ($userLevel === 'beginner') {
        $body = $entry['beginner'] ?? ($entry['summary'] ?? "");
    } elseif ($userLevel === 'high') {
        $body = $entry['deep_dive'] ?? ($entry['summary'] ?? "");
    } else {
        $body = $entry['summary'] ?? "";
    }

    $text = $body . ($citation ? " ($citation)" : "");

    $nextContexts = [[
        "name" => "$session/contexts/ctx_active_topic",
        "lifespanCount" => 3,
        "parameters" => [
            "active_topic" => $topicKey,
            "active_subtopic" => $subtopicKey
        ]
    ]];

    sendResponse($text, ["Tell me more", "Quiz me", "Change level"], $nextContexts);
}

// 4. FOLLOW-UP DEEP DIVE
elseif ($intentName === 'FollowUp_More_Detail') {
    $activeParams = getContextParams($outputContexts, 'ctx_active_topic');
    $topicKey = $activeParams['active_topic'] ?? '';
    $subtopicKey = $activeParams['active_subtopic'] ?? 'default';

    if ($topicKey !== '' && isset($kb['topics'][$topicKey][$subtopicKey]['deep_dive'])) {
        $entry = $kb['topics'][$topicKey][$subtopicKey];
        $text = $entry['deep_dive'] . (!empty($entry['citation']) ? " (" . $entry['citation'] . ")" : "");
        sendResponse($text, ["Quiz me", "Stress tolerance", "Virulence & biofilms", "Clinical infections"]);
    } else {
        sendResponse("Pick a topic first!", ["Stress tolerance", "Virulence & biofilms", "Clinical infections"]);
    }
}

// 5. PROGRESSIVE QUIZ
elseif ($intentName === 'Quiz_Start') {
    $quizBank = [
        'beginner' => [
            ["question" => "Why is E. faecalis hard to kill inside a tooth?", "options" => ["A) Turns into rock", "B) Survives high alkaline pH", "C) Only lives in ice"], "answer" => "B", "explanation" => "It tolerates pH 10–12 (Ran et al., 2015)."],
            ["question" => "What slimy shield blocks antibiotics?", "options" => ["A) A biofilm", "B) A shell", "C) An air capsule"], "answer" => "A", "explanation" => "Its 3D biofilm shields bacteria inside."]
        ],
        'moderate' => [
            ["question" => "Which salt level can E. faecalis tolerate?", "options" => ["A) 0.5% NaCl", "B) 6.5% NaCl", "C) 25% NaCl"], "answer" => "B", "explanation" => "It endures 6.5% NaCl osmotic stress (Solheim et al., 2014)."],
            ["question" => "What helps it stick to urinary catheters?", "options" => ["A) Ebp pili", "B) Flagella", "C) Cilia"], "answer" => "A", "explanation" => "Ebp pili drive catheter attachment (Codelia-Anjum et al., 2023)."]
        ],
        'high' => [
            ["question" => "How many genes changed at pH 10 in Ran et al. (2015)?", "options" => ["A) ~60", "B) ~613", "C) ~2,400"], "answer" => "B", "explanation" => "613 genes were differentially expressed."],
            ["question" => "Which locus regulates GelE and SprE proteases?", "options" => ["A) agr", "B) fsr", "C) luxS"], "answer" => "B", "explanation" => "The fsr system regulates GelE/SprE (Yue et al., 2022)."]
        ]
    ];

    $selected = $quizBank[$userLevel] ?? $quizBank['moderate'];
    $q1 = $selected[0];
    $total = count($selected);

    $text = ucfirst($userLevel) . " Quiz (1/$total):\n" . $q1['question'] . "\n" . implode("\n", $q1['options']);

    $nextContexts = [[
        "name" => "$session/contexts/ctx_quiz_active",
        "lifespanCount" => 5,
        "parameters" => ["q_index" => 0, "score" => 0, "quiz_level" => $userLevel]
    ]];

    sendResponse($text, ["A", "B", "C"], $nextContexts);
}

// 6. GRADE QUIZ & ADVANCE
elseif ($intentName === 'Quiz_Answer') {
    $quizState = getContextParams($outputContexts, 'ctx_quiz_active');
    $qLevel = $quizState['quiz_level'] ?? $userLevel;

    $quizBank = [
        'beginner' => [
            ["question" => "Why is E. faecalis hard to kill inside a tooth?", "options" => ["A) Turns into rock", "B) Survives high alkaline pH", "C) Only lives in ice"], "answer" => "B", "explanation" => "It tolerates pH 10–12 (Ran et al., 2015)."],
            ["question" => "What slimy shield blocks antibiotics?", "options" => ["A) A biofilm", "B) A shell", "C) An air capsule"], "answer" => "A", "explanation" => "Its 3D biofilm shields bacteria inside."]
        ],
        'moderate' => [
            ["question" => "Which salt level can E. faecalis tolerate?", "options" => ["A) 0.5% NaCl", "B) 6.5% NaCl", "C) 25% NaCl"], "answer" => "B", "explanation" => "It endures 6.5% NaCl osmotic stress (Solheim et al., 2014)."],
            ["question" => "What helps it stick to urinary catheters?", "options" => ["A) Ebp pili", "B) Flagella", "C) Cilia"], "answer" => "A", "explanation" => "Ebp pili drive catheter attachment (Codelia-Anjum et al., 2023)."]
        ],
        'high' => [
            ["question" => "How many genes changed at pH 10 in Ran et al. (2015)?", "options" => ["A) ~60", "B) ~613", "C) ~2,400"], "answer" => "B", "explanation" => "613 genes were differentially expressed."],
            ["question" => "Which locus regulates GelE and SprE proteases?", "options" => ["A) agr", "B) fsr", "C) luxS"], "answer" => "B", "explanation" => "The fsr system regulates GelE/SprE (Yue et al., 2022)."]
        ]
    ];

    $selected = $quizBank[$qLevel] ?? $quizBank['moderate'];
    $total = count($selected);
    $idx = (int) ($quizState['q_index'] ?? 0);
    $score = (int) ($quizState['score'] ?? 0);
    $currentQ = $selected[$idx] ?? null;

    if (!$currentQ) {
        sendResponse("No active quiz. Want to start one?", ["Quiz me", "Stress tolerance", "Virulence & biofilms"]);
    }

    $cleanAns = strtoupper(trim($userQuery));
    $isCorrect = ($cleanAns === $currentQ['answer'] || str_starts_with($cleanAns, $currentQ['answer'] . ')'));
    if ($isCorrect) {
        $score++;
        $feedback = "Correct! " . $currentQ['explanation'];
    } else {
        $feedback = "Not quite — it's " . $currentQ['answer'] . ". " . $currentQ['explanation'];
    }

    $nextIdx = $idx + 1;
    if ($nextIdx < $total) {
        $nextQ = $selected[$nextIdx];
        $text = "$feedback\n\n(" . ($nextIdx + 1) . "/$total) " . $nextQ['question'] . "\n" . implode("\n", $nextQ['options']);
        $nextContexts = [[
            "name" => "$session/contexts/ctx_quiz_active",
            "lifespanCount" => 5,
            "parameters" => ["q_index" => $nextIdx, "score" => $score, "quiz_level" => $qLevel]
        ]];
        sendResponse($text, ["A", "B", "C"], $nextContexts);
    } else {
        $percent = round(($score / $total) * 100);
        $text = "$feedback\n\nDone! Score: $score/$total ($percent%).";
        $nextContexts = [[
            "name" => "$session/contexts/ctx_quiz_active",
            "lifespanCount" => 0
        ]];
        sendResponse($text, ["Change level", "Quiz me", "Stress tolerance", "Clinical infections"], $nextContexts);
    }
}

// 7. GRACEFUL FALLBACK
else {
    $text = "I can't answer that yet—I only teach E. faecalis! Try one of these:";
    sendResponse($text, [
        "How does it survive high pH?",
        "What are its virulence factors?",
        "Why do UTI antibiotics fail?",
        "Quiz me"
    ]);
}