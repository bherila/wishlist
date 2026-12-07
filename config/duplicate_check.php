<?php

/*
| The duplicate check (docs/DOMAIN.md, "Other gifts"): when an owner adds or edits an item, ask a
| model whether it is one of the other gifts a guest already got. Each guest's gifts are checked
| separately, so a request carries one person's gifts and the item, nothing else.
|
| Which model answers, in order:
|   1. The deployment's key (genai config: GENAI_PROVIDER and that provider's key, for example
|      ANTHROPIC_API_KEY and ANTHROPIC_MODEL), while this month's spend is under the budget.
|   2. The guest's own key, set with ai_key.update.
|   3. The guest's own AI client: the request waits in their GenAI mailbox for an agent they
|      connect over MCP (claim_genai_request ... complete_genai_request). Needs GENAI_MCP_ENABLED.
*/

return [
    'enabled' => (bool) env('DUPLICATE_CHECK_ENABLED', true),

    // The provider of the deployment's key: anthropic, gemini or bedrock. Blank: no deployment key.
    'provider' => env('DUPLICATE_CHECK_PROVIDER', env('GENAI_PROVIDER')),

    // Spend of the deployment's key per calendar month (UTC), in US dollars. 0 turns it off.
    'monthly_budget_usd' => (float) env('DUPLICATE_CHECK_MONTHLY_BUDGET_USD', 5),

    // The deployment model's price per million tokens, for the budget. Defaults: Claude Opus 5.5.
    'price_per_million' => [
        'input' => (float) env('DUPLICATE_CHECK_PRICE_INPUT', 4.0),
        'output' => (float) env('DUPLICATE_CHECK_PRICE_OUTPUT', 20.0),
    ],

    // Minutes to wait after an edit, so a burst of edits is checked once.
    'delay_minutes' => (int) env('DUPLICATE_CHECK_DELAY_MINUTES', 1),

    // The mailbox fallback (3. above). Also needs GENAI_MCP_ENABLED=true.
    'mailbox' => (bool) env('DUPLICATE_CHECK_MAILBOX', true),
];
