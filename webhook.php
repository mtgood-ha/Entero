<?php
// Tell Google Dialogflow ES that our PHP server is returning valid JSON
header('Content-Type: application/json');

// 1. Read the raw JSON POST data sent by Google Dialogflow ES
$rawInput = file_get_contents('php://input');
$request = json_decode($rawInput, true);

// Safety check: If someone visits webhook.php directly in a browser without POST data
if (!$request || !isset($request['queryResult'])) {
    echo json_encode(['fulfillmentText' => 'Entero webhook is active and waiting for Dialogflow.']);
    exit;
}

// 2. Load your 100% journal-verified knowledge base and quiz bank
$kbData = json_decode(file_get_contents(__DIR__ . '/kb_entero.json'), true);

// 3. Extract the matched Intent, user's text, parameters, contexts, and session ID
$intentName = $request['queryResult']['intent']['displayName'] ?? '';
$userText   = strtolower(trim($request['queryResult']['queryText'] ?? ''));
$parameters = $request['queryResult']['parameters'] ?? [];
$contexts   = $request['queryResult']['outputContexts'] ?? [];
$session    = $request['session'] ?? 'default_session';

// Helper function to read stored variables from Dialogflow's active Output Contexts
function getContextParam($contexts, $contextShortName, $paramName) {
    foreach ($contexts as $ctx) {
        if (strpos($ctx['name'], $contextShortName) !== false) {
            return $ctx['parameters'][$paramName] ?? null;
        }
    }
    return null;
}

// Default fallback reply if no matching branch runs
$replyText = "I didn't quite catch that. Ask me how Enterococcus faecalis survives extreme conditions, how it infects the body, or say 'quiz me'!";
$outputContexts = [];

// 4. Route the conversation based on which Dialogflow Intent matched
switch ($intentName) {

    // CASE A: Main Educational Topics (Stress Tolerance, Virulence, Clinical Infections)
    case 'Learn_Stress_Tolerance':
    case 'Learn_Virulence':
    case 'Learn_Clinical_Infections':
        // Map the Dialogflow Intent name to the matching top-level key in kb_entero.json
        $topicMap = [
            'Learn_Stress_Tolerance'    => 'stress_tolerance',
            'Learn_Virulence'           => 'virulence',
            'Learn_Clinical_Infections' => 'clinical_infections'
        ];
        $topicKey = $topicMap[$intentName];

        // Check if Dialogflow extracted a specific subtopic entity (e.g., alkaline_ph, salt, biofilm, antibiotics)
        $subtopicKey = 'default';
        foreach ($parameters as $paramValue) {
            if (!empty($paramValue) && isset($kbData['topics'][$topicKey][$paramValue])) {
                $subtopicKey = $paramValue;
                break;
            }
        }

        // Fetch the short explanation and natural conversational follow-up prompt
        $entry = $kbData['topics'][$topicKey][$subtopicKey];
        $replyText = $entry['short'] . "\n\n" . $entry['prompt'];

        // Save active topic & subtopic in a Dialogflow Context so "Tell me more" works on the next turn
        $outputContexts[] = [
            'name' => $session . '/contexts/ctx_active_topic',
            'lifespanCount' => 3,
            'parameters' => [
                'topic'    => $topicKey,
                'subtopic' => $subtopicKey
            ]
        ];
        break;

    // CASE B: User says "Tell me more" / "Go deeper" on the topic they were just discussing
    case 'FollowUp_More_Detail':
        // Read which topic was saved in ctx_active_topic during the previous turn
        $activeTopic    = getContextParam($contexts, 'ctx_active_topic', 'topic') ?? 'stress_tolerance';
        $activeSubtopic = getContextParam($contexts, 'ctx_active_topic', 'subtopic') ?? 'default';

        // Fetch the deeper molecular/clinical explanation from kb_entero.json
        $entry = $kbData['topics'][$activeTopic][$activeSubtopic] ?? $kbData['topics']['stress_tolerance']['default'];
        $replyText = "Here is the deeper science:\n" . $entry['deep'] . "\n\nReady to try a quick quiz question, or want to explore another topic?";
        break;

    // CASE C: User starts the 5-question interactive quiz
    case 'Quiz_Start':
        $qIndex = 0; // Start at Question 1 (array index 0)
        $quizItem = $kbData['quiz'][$qIndex];

        $replyText = "Let's test your knowledge on Enterococcus faecalis! You can reply with A, B, C, or explain in your own words.\n\n"
                   . $quizItem['question'] . "\n" . $quizItem['options'];

        // Save current question index and score inside Dialogflow Context memory
        $outputContexts[] = [
            'name' => $session . '/contexts/ctx_quiz_active',
            'lifespanCount' => 5,
            'parameters' => [
                'q_index' => 0,
                'score'   => 0
            ]
        ];
        break;

    // CASE D: User submits an answer to a quiz question
    case 'Quiz_Answer':
        $qIndex = (int)(getContextParam($contexts, 'ctx_quiz_active', 'q_index') ?? 0);
        $score  = (int)(getContextParam($contexts, 'ctx_quiz_active', 'score') ?? 0);
        $totalQ = count($kbData['quiz']);

        if ($qIndex < $totalQ) {
            $currentQ = $kbData['quiz'][$qIndex];

            // Grade the answer: checks if the user typed the option letter OR a valid scientific keyword
            $isCorrect = false;
            foreach ($currentQ['keywords'] as $kw) {
                if ($userText === $kw || (strlen($kw) > 1 && strpos($userText, $kw) !== false)) {
                    $isCorrect = true;
                    break;
                }
            }

            if ($isCorrect) {
                $score++;
                $feedback = "Spot on! " . $currentQ['explanation'];
            } else {
                $feedback = "Not quite—the right answer is " . strtoupper($currentQ['answer']) . ". " . $currentQ['explanation'];
            }

            // Check if there are more questions left
            $nextIndex = $qIndex + 1;
            if ($nextIndex < $totalQ) {
                $nextQ = $kbData['quiz'][$nextIndex];
                $replyText = $feedback . "\n\n" . $nextQ['question'] . "\n" . $nextQ['options'];

                // Update context with the next question number and updated score
                $outputContexts[] = [
                    'name' => $session . '/contexts/ctx_quiz_active',
                    'lifespanCount' => 5,
                    'parameters' => [
                        'q_index' => $nextIndex,
                        'score'   => $score
                    ]
                ];
            } else {
                // Quiz finished! Calculate percentage and clear quiz context (lifespanCount = 0)
                $percent = round(($score / $totalQ) * 100);
                $replyText = $feedback . "\n\nQuiz Complete! You scored {$score}/{$totalQ} ({$percent}%). "
                           . "Feel free to ask me any other question about E. faecalis, or say 'quiz me' anytime to practice again!";

                $outputContexts[] = [
                    'name' => $session . '/contexts/ctx_quiz_active',
                    'lifespanCount' => 0
                ];
            }
        }
        break;
}

// 5. Package and send the final JSON response back to Dialogflow ES
$response = [
    'fulfillmentText' => $replyText
];

if (!empty($outputContexts)) {
    $response['outputContexts'] = $outputContexts;
}

echo json_encode($response);
?>