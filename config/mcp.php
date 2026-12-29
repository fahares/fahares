<?php

/*
 * The review connector (step 14.892): the remote MCP server at /mcp/review, which a reviewer's own assistant reaches
 * after signing in on the site (OAuth, Laravel Passport).
 */
return [

    // Where an assistant may send the reviewer back after sign-in. Only the hosts listed here may register as a client.
    'redirect_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_REDIRECT_DOMAINS', 'https://claude.ai,https://claude.com'))))),

    // No desktop client with a private scheme (cursor://, vscode://) is let in
    'custom_schemes' => [],

    'authorization_server' => null,

    'tool_search' => [
        'max_tool_calls' => 10,
        'max_output_bytes' => 65_536,
    ],

    // The site calls no MCP server of others
    'clients' => [],

    // How long a rehearsal's code can still be committed
    'review_code_minutes' => 15,
];
