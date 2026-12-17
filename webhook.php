<?php
// Set response headers to JSON so Google Dialogflow ES parses the output properly
header('Content-Type: application/json; charset=utf-8');

// Set default timezone to Kuala Lumpur (UTC+8) for accurate time-based greetings
date_default_timezone_set('Asia/Kuala_Lumpur');

// 1. Read the raw JSON POST payload sent by Dialogflow ES
$rawInput = file_get_contents('php://input');
$request = json_decode($rawInput, true);

// If opened directly in a web browser (GET request with no Dialogflow JSON), show an active status check
if (!$request || !isset($request['queryResult'])) {
    echo json_encode([
        "fulfillmentText" => "Entero webhook is active and waiting for Dialogflow."
    ]);
    exit;
}

// 2. Load the local peer-reviewed knowledge base (kb_entero.json)
$kbFile = __DIR__ . '/kb_entero.json';
if (!file_exists($kbFile)) {
    echo json_encode([
        "fulfillmentText" => "System error: kb_entero.json was not found on the server."
    ]);
    exit;
}
$kb = json_decode(file_get_contents($kbFile), true);

// 3. Extract core Dialogflow ES fields (Session path, Intent name, Parameters, Active Contexts, Raw user text)
$session = $request['session'] ?? '';
$queryResult = $request['queryResult'];
$intentName = $queryResult['intent']['displayName'] ?? '';
$parameters = $queryResult['parameters'] ?? [];
$outputContexts = $queryResult['outputContexts'] ?? [];
$userQuery = trim($queryResult['queryText'] ?? '');

// Helper function to read values stored inside a specific active Dialogflow context
function getContextParams(array $contexts, string $targetName): array {
    foreach ($contexts as $ctx) {
        if (isset($ctx['name']) && str_ends_with($ctx['name'], '/contexts/' . $targetName)) {
            return $ctx['parameters'] ?? [];
        }
    }
    return [];
}

// Default response variables
$fulfillmentText = "I'm not sure how to answer that yet. Try asking about stress tolerance, virulence factors, clinical infections, or type 'quiz me'!";
$nextContexts = [];

// =========================================================================
// ROUTE 1: TIME-BASED GREETING (Default Welcome Intent)
// =========================================================================
if ($intentName === 'Default Welcome Intent') {
    $hour = (int) date('G'); // Returns current hour from 0 to 23

    if ($hour >= 5 && $hour < 12) {
        $greeting = "Good morning";
    } elseif ($hour >= 12 && $hour < 18) {
        $greeting = "Good afternoon";
    } elseif ($hour >= 18 && $hour < 22) {
        $greeting = "Good evening";
    } else {
        $greeting = "Good night";
    }

    $fulfillmentText = "$greeting! Welcome to Entero, your microbiology learning tutor for Enterococcus faecalis. Please enter your name before we start:";

    // Activate a context so the next user message is captured as their name
    $nextContexts[] = [
        "name" => "$session/contexts/ctx_awaiting_name",
        "lifespanCount" => 2
    ];
}

// =========================================================================
// ROUTE 2: CAPTURE USER NAME (Name_Collection Intent)
// =========================================================================
elseif ($intentName === 'Name_Collection') {
    // Handle both @sys.person (array with 'name' key) and plain text fallback
    $personParam = $parameters['person'] ?? $parameters['given-name'] ?? '';
    if (is_array($personParam)) {
        $userName = trim($personParam['name'] ?? '');
    } else {
        $userName = trim((string) $personParam);
    }

    // Fallback to raw user input if entity extraction was empty
    if ($userName === '') {
        $userName = ucfirst($userQuery);
    }

    $fulfillmentText = "Nice to meet you, $userName! I'm Entero, grounded in 6 peer-reviewed studies on Enterococcus faecalis.\n\n"
                     . "You can ask me about:\n"
                     . "• Stress tolerance (alkaline root canals, heat, 6.5% NaCl)\n"
                     . "• Virulence factors & biofilms (Ebp pili, Ace, fsr quorum sensing)\n"
                     . "• Clinical infections & antibiotic resistance\n\n"
                     . "Or type 'quiz me' anytime to test your knowledge!";

    // Clear the awaiting_name context
    $nextContexts[] = [
        "name" => "$session/contexts/ctx_awaiting_name",
        "lifespanCount" => 0
    ];
}

// =========================================================================
// ROUTE 3: CORE KNOWLEDGE MODULES (Stress, Virulence, Clinical)
// =========================================================================
elseif (in_array($intentName, ['Learn_Stress_Tolerance', 'Learn_Virulence', 'Learn_Clinical_Infections'], true)) {
    // Map each Dialogflow intent to its corresponding topic key and entity parameter
    $topicMap = [
        'Learn_Stress_Tolerance'   => ['topic' => 'stress_tolerance',    'param' => 'subtopic_stress'],
        'Learn_Virulence'          => ['topic' => 'virulence_factors',   'param' => 'subtopic_virulence'],
        'Learn_Clinical_Infections'=> ['topic' => 'clinical_infections', 'param' => 'subtopic_clinical']
    ];

    $topicKey = $topicMap[$intentName]['topic'];
    $paramName = $topicMap[$intentName]['param'];

    // Check if the user mentioned a specific subtopic entity; otherwise use 'default'
    $subtopicKey = !empty($parameters[$paramName]) ? $parameters[$paramName] : 'default';
    if (!isset($kb['topics'][$topicKey][$subtopicKey])) {
        $subtopicKey = 'default';
    }

    $entry = $kb['topics'][$topicKey][$subtopicKey];
    $summary = $entry['summary'] ?? "No summary available for this subtopic.";
    $citation = $entry['citation'] ?? "";

    $fulfillmentText = $summary . ($citation ? "\n\nSource: $citation" : "")
                     . "\n\n(Reply 'tell me more' for deeper molecular details, or ask another question!)";

    // Store active topic & subtopic in ctx_active_topic so "tell me more" knows what to expand
    $nextContexts[] = [
        "name" => "$session/contexts/ctx_active_topic",
        "lifespanCount" => 3,
        "parameters" => [
            "active_topic" => $topicKey,
            "active_subtopic" => $subtopicKey
        ]
    ];
}

// =========================================================================
// ROUTE 4: FOLLOW-UP DEEP DIVE ("Tell me more")
// =========================================================================
elseif ($intentName === 'FollowUp_More_Detail') {
    $activeParams = getContextParams($outputContexts, 'ctx_active_topic');
    $topicKey = $activeParams['active_topic'] ?? '';
    $subtopicKey = $activeParams['active_subtopic'] ?? 'default';

    if ($topicKey !== '' && isset($kb['topics'][$topicKey][$subtopicKey]['deep_dive'])) {
        $entry = $kb['topics'][$topicKey][$subtopicKey];
        $deepDive = $entry['deep_dive'];
        $citation = $entry['citation'] ?? "";

        $fulfillmentText = "🔬 Deeper Molecular Breakdown:\n" . $deepDive
                         . ($citation ? "\n\nReference: $citation" : "");

        // Keep context alive in case the user continues exploring
        $nextContexts[] = [
            "name" => "$session/contexts/ctx_active_topic",
            "lifespanCount" => 2,
            "parameters" => [
                "active_topic" => $topicKey,
                "active_subtopic" => $subtopicKey
            ]
        ];
    } else {
        $fulfillmentText = "Please ask about a specific topic first (such as alkaline pH survival, biofilms, or UTI antibiotic resistance), and then say 'tell me more'!";
    }
}

// =========================================================================
// ROUTE 5: START 5-QUESTION QUIZ (Quiz_Start Intent)
// =========================================================================
elseif ($intentName === 'Quiz_Start') {
    $questions = $kb['quiz'] ?? [];
    if (empty($questions)) {
        $fulfillmentText = "Quiz questions are currently unavailable in kb_entero.json.";
    } else {
        $q1 = $questions[0];
        $total = count($questions);

        $fulfillmentText = "🧪 Enterococcus faecalis Knowledge Quiz (Question 1 of $total):\n\n"
                         . $q1['question'] . "\n"
                         . implode("\n", $q1['options']) . "\n\n"
                         . "Reply with A, B, or C (or type the answer):";

        // Initialize quiz state at index 0 and score 0
        $nextContexts[] = [
            "name" => "$session/contexts/ctx_quiz_active",
            "lifespanCount" => 5,
            "parameters" => [
                "q_index" => 0,
                "score" => 0
            ]
        ];
    }
}

// =========================================================================
// ROUTE 6: GRADE QUIZ & ADVANCE TO NEXT QUESTION (Quiz_Answer Intent)
// =========================================================================
elseif ($intentName === 'Quiz_Answer') {
    $quizState = getContextParams($outputContexts, 'ctx_quiz_active');
    $questions = $kb['quiz'] ?? [];
    $total = count($questions);

    if (empty($quizState) || !isset($quizState['q_index']) || $total === 0) {
        $fulfillmentText = "No active quiz session found. Type 'quiz me' to start a new 5-question quiz!";
    } else {
        $currentIndex = (int) $quizState['q_index'];
        $score = (int) ($quizState['score'] ?? 0);
        $currentQ = $questions[$currentIndex];

        // Normalize user's answer and check against correct letter (e.g., "B") or keyword
        $cleanUserAns = strtolower(trim($userQuery));
        $correctLetter = strtolower(trim($currentQ['answer'] ?? ''));
        $correctKeyword = strtolower(trim($currentQ['keyword'] ?? ''));

        $isCorrect = ($cleanUserAns === $correctLetter)
                  || (str_starts_with($cleanUserAns, $correctLetter . ')'))
                  || (str_starts_with($cleanUserAns, $correctLetter . '.'))
                  || ($correctKeyword !== '' && str_contains($cleanUserAns, $correctKeyword));

        if ($isCorrect) {
            $score++;
            $feedback = "✅ Correct! " . ($currentQ['explanation'] ?? '');
        } else {
            $feedback = "❌ Not quite—the correct answer is " . strtoupper($correctLetter) . ". " . ($currentQ['explanation'] ?? '');
        }

        $nextIndex = $currentIndex + 1;

        // Check if there are more questions remaining
        if ($nextIndex < $total) {
            $nextQ = $questions[$nextIndex];
            $qNum = $nextIndex + 1;

            $fulfillmentText = "$feedback\n\n"
                             . "Question $qNum of $total:\n"
                             . $nextQ['question'] . "\n"
                             . implode("\n", $nextQ['options']);

            // Advance q_index and carry over updated score
            $nextContexts[] = [
                "name" => "$session/contexts/ctx_quiz_active",
                "lifespanCount" => 5,
                "parameters" => [
                    "q_index" => $nextIndex,
                    "score" => $score
                ]
            ];
        } else {
            // Quiz completed — calculate final percentage and clear quiz context
            $percent = round(($score / $total) * 100);
            $fulfillmentText = "$feedback\n\n"
                             . "🎉 Quiz Complete! Your final score is $score / $total ($percent%).\n"
                             . "Type 'quiz me' to try again or ask me any question about Enterococcus faecalis!";

            $nextContexts[] = [
                "name" => "$session/contexts/ctx_quiz_active",
                "lifespanCount" => 0
            ];
        }
    }
}

// 4. Send the final JSON response back to Google Dialogflow ES
$responsePayload = [
    "fulfillmentText" => $fulfillmentText
];

if (!empty($nextContexts)) {
    $responsePayload["outputContexts"] = $nextContexts;
}

echo json_encode($responsePayload, JSON_UNESCAPED_UNICODE);