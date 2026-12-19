#!/usr/bin/env php
<?php

/*
 * Stands in for Claude Code in the tests: speaks the same JSON lines on stdin and stdout. What it does depends on the
 * user's message: "plain" uses a tool that needs no permission, "ask" asks for one and waits for the answer,
 * "cancel" asks and withdraws the question, "wait" goes on until it is interrupted.
 */

$out = function (array $event): void {
    fwrite(STDOUT, json_encode($event)."\n");
    fflush(STDOUT);
};
$read = function (): ?array {
    $line = fgets(STDIN);

    return $line === false ? null : json_decode($line, true);
};

$args = implode(' ', array_slice($argv, 1));
$session = preg_match('/--(?:resume|session-id) (\S+)/', $args, $m) ? $m[1] : 'none';

while (($message = $read()) !== null) {
    if (($message['type'] ?? '') === 'control_request' && ($message['request']['subtype'] ?? '') === 'initialize') {
        $out(['type' => 'control_response', 'response' => ['subtype' => 'success', 'request_id' => $message['request_id'], 'response' => []]]);

        continue;
    }

    if (($message['type'] ?? '') !== 'user') {
        continue;
    }

    $text = $message['message']['content'];
    $out(['type' => 'system', 'subtype' => 'init', 'session_id' => $session, 'model' => preg_match('/--model (\S+)/', $args, $mm) ? "claude-{$mm[1]}-test" : 'claude-default-test']);
    $out(['type' => 'assistant', 'message' => ['content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'tool_use', 'id' => 'tool-1', 'name' => 'Bash', 'input' => ['command' => 'php artisan admin:status']]]]]);

    if (str_contains($text, 'risky')) {
        // A risky command: auto mode must leave it to the user. The question is withdrawn after a moment.
        $out(['type' => 'control_request', 'request_id' => 'risky-1', 'request' => ['subtype' => 'can_use_tool', 'tool_name' => 'Bash', 'input' => ['command' => 'ssh vito@203.0.113.1 "sudo rm -rf /home/old"'], 'permission_suggestions' => []]]);
        usleep(800000);
        $out(['type' => 'control_cancel_request', 'request_id' => 'risky-1']);
        $output = 'not asked any more';
    } elseif (str_contains($text, 'ask') || str_contains($text, 'cancel')) {
        $out(['type' => 'control_request', 'request_id' => 'pre-1', 'request' => [
            'subtype' => 'can_use_tool', 'tool_name' => 'Bash', 'display_name' => 'Bash', 'input' => ['command' => 'php artisan admin:status'],
            'description' => 'Show the status', 'tool_use_id' => 'tool-1',
            'permission_suggestions' => [['type' => 'addRules', 'rules' => [['toolName' => 'Bash', 'ruleContent' => 'php artisan admin:status']], 'behavior' => 'allow', 'destination' => 'localSettings'], ['type' => 'setMode', 'mode' => 'acceptEdits', 'destination' => 'session']],
        ]]);

        if (str_contains($text, 'cancel')) {
            $out(['type' => 'control_cancel_request', 'request_id' => 'pre-1']);
            $output = 'not asked any more';
        } else {
            $answer = $read();
            $output = 'answer: '.json_encode($answer['response']['response'] ?? null);
        }
    } elseif (str_contains($text, 'wait')) {
        while (($next = $read()) !== null && ($next['request']['subtype'] ?? '') !== 'interrupt') {
            // Working until it is told to stop.
        }

        $out(['type' => 'result', 'subtype' => 'error_during_execution', 'is_error' => true, 'duration_ms' => 10, 'total_cost_usd' => 0.01]);

        continue;
    } else {
        $output = "{\n  \"mode\": \"admin\"\n}";
    }

    $out(['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'tool_use_id' => 'tool-1', 'content' => [['type' => 'text', 'text' => $output]], 'is_error' => false]]]]);
    $out(['type' => 'assistant', 'message' => ['content' => [['type' => 'text', 'text' => "Session {$session}. **Nothing** needs attention."]]]]);
    $out(['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'duration_ms' => 1200, 'total_cost_usd' => 0.25]);
}
