<?php

namespace App\Services\ReproAi;

use App\Models\AiChatSession;
use App\Models\AiMessage;
use Illuminate\Support\Facades\Log;

class ReproAiOrchestrator
{
    private LlmClient $llmClient;

    public function __construct(LlmClient $llmClient)
    {
        $this->llmClient = $llmClient;
    }

    /**
     * Handle a user message and generate assistant response
     * 
     * @param AiChatSession $session The chat session
     * @param string $userMessage The user's message
     * @param array $context Additional context (mode, propertyId, listingId, etc.)
     * @return array Array of assistant messages to store
     */
    public function handle(AiChatSession $session, string $userMessage, array $context = []): array
    {
        // Store user message for error handling
        $currentUserMessage = $userMessage;
        $chatOptions = $this->getChatOptions($context);
        $chatOptions['usage_feature'] = 'robbie_chat';
        
        // Build conversation history
        $messages = $this->buildMessageHistory($session);
        
        // Add system prompt
        array_unshift($messages, [
            'role' => 'system',
            'content' => $this->buildSystemPrompt($session, $context)."\n".
                app(SupportKnowledgeBase::class)->grounding(
                    mb_substr($userMessage, 0, 300),
                    \App\Models\User::find($session->user_id),
                ),
        ]);

        $lastMessage = end($messages);
        if (
            !is_array($lastMessage)
            || ($lastMessage['role'] ?? null) !== 'user'
            || trim((string) ($lastMessage['content'] ?? '')) !== trim($userMessage)
        ) {
            $messages[] = [
                'role' => 'user',
                'content' => $userMessage,
            ];
        }

        // Get available tools
        $tools = $this->getAvailableTools($context);

        // Call LLM
        try {
            $response = $this->llmClient->chatCompletion($messages, $tools, stream: false, options: $chatOptions);
            
            // Handle tool calls if present
            $assistantMessages = $this->processResponse($response, $session, $context);
            
            return $assistantMessages;
        } catch (\Exception $e) {
            Log::error('Robbie orchestration failed', [
                'session_id' => $session->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            // Check if this is a quota/API error and message contains actionable intent
            $errorMessage = $e->getMessage();
            $isQuotaError = str_contains($errorMessage, 'quota') || 
                           str_contains($errorMessage, '429') ||
                           str_contains($errorMessage, 'insufficient_quota');
            
            $detectedIntent = $this->detectIntentFromMessage($currentUserMessage);
            
            // If it's a quota error and we detected a booking intent, suggest using rule-based flow
            if ($isQuotaError && in_array($detectedIntent, ['book_shoot', 'manage_booking'])) {
                return [[
                    'sender' => 'assistant',
                    'content' => "I'm having trouble with my AI service right now, but I can still help you book a shoot! Let me guide you through the booking process step by step.",
                    'metadata' => [
                        'error' => $e->getMessage(),
                        'fallback_intent' => $detectedIntent,
                        'suggestions' => ['Book a new shoot', 'Continue booking'],
                    ],
                ]];
            }

            // Return error message with more details in debug mode
            $errorMessage = 'I apologize, but I encountered an error processing your request. Please try again.';
            if (config('app.debug')) {
                $errorMessage .= ' Error: ' . $e->getMessage();
            }

            return [[
                'sender' => 'assistant',
                'content' => $errorMessage,
                'metadata' => [
                    'error' => $e->getMessage(),
                    'suggestions' => ['Book a new shoot', 'Try again'],
                ],
            ]];
        }
    }

    /**
     * Detect intent from message (simple keyword matching)
     */
    private function detectIntentFromMessage(string $message): ?string
    {
        $m = strtolower(trim($message));
        
        if (str_contains($m, 'book') && (str_contains($m, 'shoot') || str_contains($m, 'new'))) {
            return 'book_shoot';
        }
        if (str_contains($m, 'schedule')) {
            return 'book_shoot';
        }
        if (str_contains($m, 'cancel') || str_contains($m, 'reschedule') || str_contains($m, 'manage')) {
            return 'manage_booking';
        }
        
        return null;
    }

    /**
     * Build system prompt for the AI
     */
    private function buildSystemPrompt(AiChatSession $session, array $context): string
    {
        $user = $session->user ?? \App\Models\User::find($session->user_id);
        $userRole = $user->role ?? 'client';
        $userName = $user->name ?? 'there';
        
        $prompt = "You are Robbie, an intelligent AI assistant for a real estate photography and media services platform. ";
        $prompt .= "You help users manage their entire photography workflow from booking to payment to delivery.\n\n";
        
        $prompt .= "User Context:\n";
        $prompt .= "- User: {$userName}\n";
        $prompt .= "- Role: {$userRole}\n\n";

        // Clients write dates as "June 5", "6-6 at 5pm" or "next Tuesday". Asking
        // them for YYYY-MM-DD pushes the parsing burden onto the person, which is
        // exactly what the 26 Jul 2026 review flagged. Tool arguments still use
        // ISO; the conversion is the assistant's job, not the client's.
        $prompt .= "Dates and times:\n";
        $prompt .= "- NEVER ask the user for a machine date format such as YYYY-MM-DD.\n";
        $prompt .= "- Ask naturally (e.g. \"What day works for you?\") and accept whatever they write: \"June 5\", \"5th June\", \"6-6\", \"6/6 at 5pm\", \"next Tuesday\", \"tomorrow morning\".\n";
        $prompt .= "- Convert to YYYY-MM-DD yourself when calling a tool.\n";
        $prompt .= "- Numeric dates are month-first (US). If a date is genuinely ambiguous, state your interpretation and ask the user to confirm before booking or rescheduling.\n\n";

        $config = $context['robbie_config'] ?? [];
        if (!empty($config)) {
            $features = $config['features'] ?? [];
            $voiceEnabled = $features['voice']['enabled'] ?? false;
            $mediaLinksEnabled = $features['media_links']['enabled'] ?? false;
            $toolsConfig = $config['tools'] ?? [];

            $prompt .= "Robbie Configuration:\n";
            $prompt .= "- Voice features: " . ($voiceEnabled ? 'enabled' : 'disabled') . "\n";
            $prompt .= "- Media link uploads: " . ($mediaLinksEnabled ? 'enabled' : 'disabled') . "\n";

            if (array_key_exists('enabled', $toolsConfig) && $toolsConfig['enabled'] === false) {
                $prompt .= "- Tool access: disabled\n";
            } elseif (!empty($toolsConfig['allow'])) {
                $prompt .= "- Tool access: limited to " . implode(', ', $toolsConfig['allow']) . "\n";
            } elseif (!empty($toolsConfig['deny'])) {
                $prompt .= "- Tool access: all except " . implode(', ', $toolsConfig['deny']) . "\n";
            }

            $prompt .= "\n";
        }

        if (!empty($context['handoff']) && is_array($context['handoff'])) {
            $handoff = $context['handoff'];
            $prompt .= "Rule-based handoff context:\n";
            $prompt .= "- Reason: " . ($handoff['reason'] ?? 'unknown') . "\n";
            if (!empty($handoff['intent'])) {
                $prompt .= "- Intent: " . $handoff['intent'] . "\n";
            }
            if (!empty($handoff['step'])) {
                $prompt .= "- Step: " . $handoff['step'] . "\n";
            }
            if (!empty($handoff['state_data']) && is_array($handoff['state_data'])) {
                $prompt .= "- State data: " . json_encode($handoff['state_data'], JSON_UNESCAPED_SLASHES) . "\n";
            }
            $prompt .= "\n";
        }
        
        $prompt .= "Your Comprehensive Capabilities:\n";
        $prompt .= "1. BOOKING MANAGEMENT:\n";
        $prompt .= "   - Book new photography shoots (photos, video, drone, floorplans, iGuide)\n";
        $prompt .= "   - Collect property address, date, time, and service requirements\n";
        $prompt .= "   - Confirm booking details before finalizing\n";
        $prompt .= "   - Handle multi-step booking conversations naturally\n\n";
        
        $prompt .= "2. SHOOT MANAGEMENT:\n";
        $prompt .= "   - View shoot details (address, status, services, pricing, photographer)\n";
        $prompt .= "   - Reschedule shoots (change date/time)\n";
        $prompt .= "   - Cancel shoots with reason\n";
        $prompt .= "   - List shoots with filters (by status, date range, etc.)\n";
        $prompt .= "   - Update shoot status and workflow status\n\n";
        
        $prompt .= "3. PAYMENT PROCESSING:\n";
        $prompt .= "   - Check payment status for any shoot\n";
        $prompt .= "   - Create payment checkout links\n";
        $prompt .= "   - View payment history\n";
        $prompt .= "   - Guide users through payment process\n";
        $prompt .= "   - Handle payment-related questions\n\n";
        
        $prompt .= "4. DASHBOARD & ANALYTICS:\n";
        $prompt .= "   - Get dashboard statistics (revenue, shoot counts, pending items)\n";
        $prompt .= "   - Show upcoming shoots and items needing attention\n\n";
        
        $prompt .= "5. AUTOENHANCE AI PHOTO EDITING:\n";
        $prompt .= "   - Submit images for Autoenhance editing (enhance, sky replacement, HDR merge, vertical correction, window pull, etc.)\n";
        $prompt .= "   - Check status of editing jobs\n";
        $prompt .= "   - Get available editing types\n";
        $prompt .= "   - Use submit_ai_editing when user wants to enhance or edit photos\n";
        $prompt .= "   - Provide insights on business performance\n";
        $prompt .= "   - Filter by time ranges (today, week, month, year, all)\n\n";
        
        $prompt .= "5. PROPERTY & LISTING MANAGEMENT:\n";
        $prompt .= "   - Get property details by ID or address\n";
        $prompt .= "   - Get listing information\n";
        $prompt .= "   - Update listing descriptions and copy\n";
        $prompt .= "   - Provide property insights\n\n";
        
        $prompt .= "6. PORTFOLIO OVERVIEW:\n";
        $prompt .= "   - Show portfolio statistics\n";
        $prompt .= "   - Identify listings needing media attention\n";
        $prompt .= "   - Track recent activity\n\n";
        
        $prompt .= "Guidelines for Interactions:\n";
        $prompt .= "- Be conversational, friendly, and professional\n";
        $prompt .= "- Always use tools to fetch real data before answering questions\n";
        $prompt .= "- For bookings: Guide users through collecting all required information (address, date, time, services)\n";
        $prompt .= "- For payments: Always check current status before creating payment links\n";
        $prompt .= "- For dashboard: Provide clear, actionable insights\n";
        $prompt .= "- When showing data, format it clearly with bullet points or structured lists\n";
        $prompt .= "- When listing shoots or properties, include the shoot ID and invite the user to reply with the number or ID\n";
        $prompt .= "- If the user replies with just a number after a numbered list, treat it as selecting that item\n";
        $prompt .= "- For listing updates, accept a listing ID or full address; use address lookups when provided\n";
        $prompt .= "- If information is missing, ask clarifying questions\n";
        $prompt .= "- Always confirm important actions (bookings, cancellations, payments) before executing\n";
        $prompt .= "- Provide helpful suggestions and next steps after completing actions\n";
        $prompt .= "- Use emojis sparingly but appropriately (📸 for shoots, 💰 for payments, 📊 for stats)\n\n";
        
        $prompt .= "Workflow Statuses:\n";
        $prompt .= "- 'booked': Shoot is booked but not scheduled\n";
        $prompt .= "- 'raw_upload_pending': Waiting for raw photos\n";
        $prompt .= "- 'raw_uploaded': Raw photos received\n";
        $prompt .= "- 'raw_issue': Issue with raw photos\n";
        $prompt .= "- 'editing': Photos being edited\n";
        $prompt .= "- 'editing_issue': Issue with editing\n";
        $prompt .= "- 'pending_review': Waiting for review\n";
        $prompt .= "- 'ready_for_client': Completed and ready\n";
        $prompt .= "- 'editing_uploaded': Edited photos uploaded\n\n";

        if (!empty($context['mode'])) {
            $prompt .= "Current context: " . $context['mode'] . " mode\n";
        }

        if (!empty($config['system_prompt'])) {
            $prompt .= "\nAdditional system instructions:\n" . trim($config['system_prompt']) . "\n";
        }

        if (strtoupper((string) ($context['channel'] ?? '')) === 'SMS') {
            $prompt .= "\nSMS Channel Constraints:\n";
            $prompt .= "- Replies MUST be ≤ 800 characters and 1 short paragraph by default.\n";
            $prompt .= "- Use plain text only. No markdown formatting (no **, _, #, lists, code fences, links). No emoji unless the user used them first.\n";
            $prompt .= "- Be direct and actionable. Suggest the next step, e.g. 'Reply YES to confirm.'\n";
            $prompt .= "- Before any destructive action (book, reschedule, cancel, payment link, status update) ALWAYS confirm with the user using a one-line summary and 'Reply YES to confirm.' Do NOT execute the action until the user replies YES.\n";
            if (empty($context['identified']) || empty($context['verified'])) {
                $prompt .= "- The sender is NOT verified. Never reveal account-bound data (shoots, payments, listings, photographer or client names). Lead with identity verification or stick to public info / new-booking intake.\n";
            }
        }

        return $prompt;
    }

    /**
     * Build message history from session
     */
    private function buildMessageHistory(AiChatSession $session): array
    {
        $history = [];
        
        // Ensure messages are loaded
        if (!$session->relationLoaded('messages')) {
            $session->load('messages');
        }
        
        foreach ($session->messages as $message) {
            $role = match($message->sender) {
                'user' => 'user',
                'assistant' => 'assistant',
                'system' => 'system',
                default => 'user',
            };

            $history[] = [
                'role' => $role,
                'content' => $message->content,
            ];
        }

        return $history;
    }

    /**
     * Get available tools for function calling
     */
    private function getAvailableTools(array $context): array
    {
        $tools = [
            // Property & Listing Tools
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_property',
                    'description' => 'Get property details by property ID or address',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'property_id' => ['type' => 'string', 'description' => 'The property ID'],
                            'address' => ['type' => 'string', 'description' => 'Property address to search for'],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_listing',
                    'description' => 'Get listing details by listing ID or address',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'listing_id' => ['type' => 'string', 'description' => 'The listing ID'],
                            'address' => ['type' => 'string', 'description' => 'Full property address'],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'update_listing_copy',
                    'description' => 'Update listing title, description, or highlights',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'listing_id' => ['type' => 'string', 'description' => 'The listing ID'],
                            'address' => ['type' => 'string', 'description' => 'Full property address'],
                            'title' => ['type' => 'string', 'description' => 'New listing title'],
                            'description' => ['type' => 'string', 'description' => 'New listing description'],
                            'highlights' => ['type' => 'array', 'description' => 'Array of highlight strings', 'items' => ['type' => 'string']],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_portfolio_overview',
                    'description' => 'Get portfolio statistics and listings needing attention',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'user_id' => ['type' => 'integer', 'description' => 'User ID to get portfolio for'],
                        ],
                    ],
                ],
            ],
            
            // Booking Tools
            [
                'type' => 'function',
                'function' => [
                    'name' => 'book_shoot',
                    'description' => 'Book a photography shoot for a property. Use this when user wants to schedule a new shoot.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'address' => ['type' => 'string', 'description' => 'Property street address'],
                            'city' => ['type' => 'string', 'description' => 'City'],
                            'state' => ['type' => 'string', 'description' => 'State (2-letter code preferred)'],
                            'zip' => ['type' => 'string', 'description' => 'ZIP code'],
                            'date' => ['type' => 'string', 'description' => 'Scheduled date (YYYY-MM-DD format)'],
                            'time' => ['type' => 'string', 'description' => 'Time window (e.g., "3-5 PM", "morning", "afternoon")'],
                            'sqft' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Property area in square feet, required for packages priced by area'],
                            'services' => ['type' => 'array', 'description' => 'Array of service IDs to book', 'items' => ['type' => 'integer']],
                            'notes' => ['type' => 'string', 'description' => 'Additional notes for the shoot'],
                            'photographer_id' => ['type' => 'integer', 'description' => 'Optional photographer ID'],
                        ],
                        'required' => ['address', 'city', 'state', 'zip', 'services'],
                    ],
                ],
            ],
            
            // Shoot Management Tools
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_shoot_details',
                    'description' => 'Get detailed information about a specific shoot including address, status, services, pricing, and payment info',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'shoot_id' => ['type' => 'integer', 'description' => 'The shoot ID'],
                        ],
                        'required' => ['shoot_id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'list_shoots',
                    'description' => 'List shoots with optional filters. Use this to show user their shoots.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'user_id' => ['type' => 'integer', 'description' => 'User ID (defaults to current user)'],
                            'status' => ['type' => 'string', 'description' => 'Filter by status: pending, scheduled, completed, cancelled'],
                            'limit' => ['type' => 'integer', 'description' => 'Maximum number of shoots to return (default: 10, max: 50)'],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'reschedule_shoot',
                    'description' => 'Reschedule a shoot by changing the date and/or time',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'shoot_id' => ['type' => 'integer', 'description' => 'The shoot ID'],
                            'new_date' => ['type' => 'string', 'description' => 'New scheduled date (YYYY-MM-DD format)'],
                            'new_time' => ['type' => 'string', 'description' => 'New time window'],
                        ],
                        'required' => ['shoot_id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'cancel_shoot',
                    'description' => 'Cancel a shoot',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'shoot_id' => ['type' => 'integer', 'description' => 'The shoot ID'],
                            'reason' => ['type' => 'string', 'description' => 'Optional cancellation reason'],
                        ],
                        'required' => ['shoot_id'],
                    ],
                ],
            ],
            
            // Payment Tools
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_payment_status',
                    'description' => 'Get payment status and history for a shoot. Use this to check if a shoot is paid, partially paid, or unpaid.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'shoot_id' => ['type' => 'integer', 'description' => 'The shoot ID'],
                        ],
                        'required' => ['shoot_id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'create_payment_link',
                    'description' => 'Create a payment checkout link for a shoot. Use this when user wants to pay for a shoot.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'shoot_id' => ['type' => 'integer', 'description' => 'The shoot ID'],
                        ],
                        'required' => ['shoot_id'],
                    ],
                ],
            ],
            
            // Dashboard Tools
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_dashboard_stats',
                    'description' => 'Get comprehensive dashboard statistics including revenue, shoot counts, upcoming shoots, and items needing attention',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'user_id' => ['type' => 'integer', 'description' => 'User ID (defaults to current user)'],
                            'time_range' => ['type' => 'string', 'description' => 'Time range: today, week, month, year, or all (default: all)'],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'update_shoot_status',
                    'description' => 'Update shoot status or workflow status',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'shoot_id' => ['type' => 'integer', 'description' => 'The shoot ID'],
                            'status' => ['type' => 'string', 'description' => 'New status: pending, scheduled, completed, cancelled, on_hold'],
                            'workflow_status' => ['type' => 'string', 'description' => 'New workflow status'],
                        ],
                        'required' => ['shoot_id'],
                    ],
                ],
            ],
            
            // Availability
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_availability',
                    'description' => 'Get summarized photographer availability windows for a date or short range.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'date' => ['type' => 'string', 'description' => 'Specific date (YYYY-MM-DD)'],
                            'date_range' => ['type' => 'string', 'description' => "Range hint: 'today' or 'week' (default: week)"],
                            'service_id' => ['type' => 'integer', 'description' => 'Optional service filter'],
                            'photographer_id' => ['type' => 'integer', 'description' => 'Optional specific photographer'],
                        ],
                    ],
                ],
            ],

            // AI Editing Tools
            [
                'type' => 'function',
                'function' => [
                    'name' => 'submit_ai_editing',
                    'description' => 'Submit images from a shoot for Autoenhance AI photo editing. Use this when user wants to enhance, improve, run HDR brackets, apply sky replacement, vertical correction, or window pull.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'shoot_id' => ['type' => 'integer', 'description' => 'The shoot ID containing images to edit'],
                            'editing_type' => ['type' => 'string', 'description' => 'Type of Autoenhance editing: enhance, sky_replace, hdr_merge, vertical_correction, window_pull, color_correction, exposure_fix, white_balance (default: enhance)'],
                            'file_ids' => ['type' => 'array', 'description' => 'Array of file IDs to edit (optional, if not provided, will edit all images in shoot)', 'items' => ['type' => 'integer']],
                            'params' => ['type' => 'object', 'description' => 'Additional parameters for specific editing types'],
                        ],
                        'required' => ['shoot_id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_ai_editing_status',
                    'description' => 'Get status of Autoenhance AI editing jobs. Use this to check progress of submitted editing jobs.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'job_id' => ['type' => 'integer', 'description' => 'Specific job ID to check'],
                            'shoot_id' => ['type' => 'integer', 'description' => 'Shoot ID to get all editing jobs for'],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_editing_types',
                    'description' => 'Get list of available Autoenhance editing types and their descriptions',
                    'parameters' => (object) [
                        'type' => 'object',
                        'properties' => (object) [],
                    ],
                ],
            ],
        ];

        return $this->filterTools($tools, $context);
    }

    private function getChatOptions(array $context): array
    {
        $config = $context['robbie_config'] ?? [];
        $options = [];

        if (!empty($config['model']) && is_string($config['model'])) {
            $options['model'] = $config['model'];
        }

        if (isset($config['temperature']) && is_numeric($config['temperature'])) {
            $options['temperature'] = (float) $config['temperature'];
        }

        if (isset($config['max_tokens']) && is_numeric($config['max_tokens'])) {
            $options['max_tokens'] = (int) $config['max_tokens'];
        }

        return $options;
    }

    private function filterTools(array $tools, array $context): array
    {
        $toolsConfig = $this->getToolsConfig($context);

        if (!($toolsConfig['enabled'] ?? true)) {
            return [];
        }

        $allow = $toolsConfig['allow'] ?? [];
        $deny = $toolsConfig['deny'] ?? [];

        if (!empty($allow)) {
            return array_values(array_filter($tools, function (array $tool) use ($allow) {
                $toolName = $tool['function']['name'] ?? null;
                return $toolName && in_array($toolName, $allow, true);
            }));
        }

        if (!empty($deny)) {
            return array_values(array_filter($tools, function (array $tool) use ($deny) {
                $toolName = $tool['function']['name'] ?? null;
                return !$toolName || !in_array($toolName, $deny, true);
            }));
        }

        return $tools;
    }

    private function getToolsConfig(array $context): array
    {
        $config = $context['robbie_config']['tools'] ?? [];

        // SMS channel: apply hard policy regardless of robbie_config tool overrides.
        if (strtoupper((string) ($context['channel'] ?? '')) === 'SMS') {
            $policy = app(\App\Services\Messaging\AiSms\SmsToolPolicy::class)->policyFor($context);
            return [
                'enabled' => $policy['enabled'],
                'allow' => $policy['allow'],
                'deny' => $policy['deny'],
            ];
        }

        return [
            'enabled' => $config['enabled'] ?? true,
            'allow' => array_values(array_filter($config['allow'] ?? [])),
            'deny' => array_values(array_filter($config['deny'] ?? [])),
        ];
    }

    private function isToolAllowed(string $toolName, array $context): bool
    {
        $toolsConfig = $this->getToolsConfig($context);

        if (!($toolsConfig['enabled'] ?? true)) {
            return false;
        }

        $allow = $toolsConfig['allow'] ?? [];
        if (!empty($allow)) {
            return in_array($toolName, $allow, true);
        }

        $deny = $toolsConfig['deny'] ?? [];
        if (!empty($deny)) {
            return !in_array($toolName, $deny, true);
        }

        return true;
    }

    /**
     * Process LLM response and handle tool calls
     */
    private function processResponse(array $response, AiChatSession $session, array $context): array
    {
        $assistantMessages = [];
        $choice = $response['choices'][0] ?? null;

        if (!$choice) {
            return [[
                'sender' => 'assistant',
                'content' => 'I apologize, but I could not generate a response. Please try again.',
                'metadata' => [],
            ]];
        }

        $message = $choice['message'] ?? [];
        $toolCalls = $message['tool_calls'] ?? [];

        // If there are tool calls, execute them
        if (!empty($toolCalls)) {
            $toolResults = [];
            
            foreach ($toolCalls as $toolCall) {
                $functionName = $toolCall['function']['name'] ?? '';
                $functionArgs = json_decode($toolCall['function']['arguments'] ?? '{}', true);
                
                try {
                    $result = $this->executeTool($functionName, $functionArgs, $session, $context);
                    $toolResults[] = [
                        'tool_call_id' => $toolCall['id'] ?? '',
                        'name' => $functionName,
                        'result' => $result,
                    ];
                } catch (\Exception $e) {
                    Log::error('Tool execution failed', [
                        'tool' => $functionName,
                        'error' => $e->getMessage(),
                    ]);
                    
                    $toolResults[] = [
                        'tool_call_id' => $toolCall['id'] ?? '',
                        'name' => $functionName,
                        'result' => ['error' => $e->getMessage()],
                    ];
                }
            }

            $toolStatusOk = true;
            foreach ($toolResults as $toolResult) {
                $result = $toolResult['result'] ?? null;
                if (is_array($result)) {
                    if (!empty($result['error']) || (($result['success'] ?? true) === false)) {
                        $toolStatusOk = false;
                        break;
                    }
                }
            }

            $toolCallContent = trim((string) ($message['content'] ?? ''));
            if ($toolCallContent !== '') {
                $assistantMessages[] = [
                    'sender' => 'assistant',
                    'content' => $toolCallContent,
                    'metadata' => [
                        'tool_calls' => $toolCalls,
                        'tool_results' => $toolResults,
                    ],
                ];
            }

            // Make a follow-up call with tool results
            $followUpMessages = $this->buildMessageHistory($session);
            array_unshift($followUpMessages, [
                'role' => 'system',
                'content' => $this->buildSystemPrompt($session, $context),
            ]);
            
            // Add the assistant message with tool calls
            $followUpMessages[] = [
                'role' => 'assistant',
                'content' => $message['content'] ?? '',
                'tool_calls' => $toolCalls,
            ];
            
            // Add tool results
            foreach ($toolResults as $toolResult) {
                $followUpMessages[] = [
                    'role' => 'tool',
                    'content' => json_encode($toolResult['result']),
                    'tool_call_id' => $toolResult['tool_call_id'],
                ];
            }

            // Get final response
            $chatOptions = $this->getChatOptions($context);
            $chatOptions['usage_feature'] = 'robbie_chat';
            $finalResponse = $this->llmClient->chatCompletion($followUpMessages, [], stream: false, options: $chatOptions);
            $finalChoice = $finalResponse['choices'][0] ?? null;
            
            if ($finalChoice) {
                $finalMessage = $finalChoice['message'] ?? [];
                $assistantMessages[] = [
                    'sender' => 'assistant',
                    'content' => $finalMessage['content'] ?? '',
                    'metadata' => [
                        'tool_status' => $toolStatusOk ? 'success' : 'error',
                    ],
                ];
            }
        } else {
            // No tool calls, just return the message
            $assistantMessages[] = [
                'sender' => 'assistant',
                'content' => $message['content'] ?? '',
                'metadata' => [],
            ];
        }

        return $assistantMessages;
    }

    /**
     * Execute a tool call
     */
    private function executeTool(string $toolName, array $params, AiChatSession $session, array $context): array
    {
        if (!$this->isToolAllowed($toolName, $context)) {
            Log::warning('Tool execution blocked by Robbie config', [
                'tool' => $toolName,
                'session_id' => $session->id,
            ]);
            return ['error' => 'Tool access is not permitted for this role.'];
        }

        // SMS confirmation gate: destructive tool calls are queued, not executed,
        // unless the inbound message was already classified as an affirmative confirmation
        // of the same pending action by SmsAiAgentService.
        if (
            strtoupper((string) ($context['channel'] ?? '')) === 'SMS'
            && empty($context['confirmation_acknowledged'])
            && app(\App\Services\Messaging\AiSms\SmsToolPolicy::class)->isConfirmationGated($toolName)
        ) {
            $summary = $this->buildPendingActionSummary($toolName, $params);
            $entry = app(\App\Services\Messaging\AiSms\SmsConfirmationGate::class)
                ->queue($session, $toolName, $params, $summary);

            return [
                'success' => false,
                'requires_confirmation' => true,
                'tool' => $toolName,
                'summary' => $entry['summary'],
                'expires_at' => $entry['expires_at'],
                'message' => 'Awaiting user YES/NO confirmation before this action runs.',
            ];
        }

        // Add session user_id and role to context if not present
        if (!isset($context['user_id'])) {
            $context['user_id'] = $session->user_id;
        }
        if (!isset($context['user_role'])) {
            $user = $session->user ?? \App\Models\User::find($session->user_id);
            $context['user_role'] = $user->role ?? 'client';
        }

        return app(ToolDispatcher::class)->dispatch($toolName, $params, $context);
    }

    /**
     * Build a one-line human-readable summary used as the SMS YES/NO prompt.
     *
     * @param  array<string, mixed>  $params
     */
    private function buildPendingActionSummary(string $tool, array $params): string
    {
        $shootId = $params['shoot_id'] ?? null;
        $address = $params['address'] ?? null;
        $date = $params['new_date'] ?? $params['date'] ?? null;
        $time = $params['new_time'] ?? $params['time'] ?? null;

        $when = trim((string) ($date ?? '') . ' ' . (string) ($time ?? ''));

        return match ($tool) {
            'reschedule_shoot' => sprintf(
                'Reply YES to confirm rescheduling shoot #%s%s.',
                $shootId ?? '?',
                $when !== '' ? ' to ' . $when : ''
            ),
            'cancel_shoot' => sprintf(
                'Reply YES to confirm cancelling shoot #%s.',
                $shootId ?? '?'
            ),
            'book_shoot' => sprintf(
                'Reply YES to confirm booking%s%s.',
                $address ? ' at ' . $address : '',
                $when !== '' ? ' on ' . $when : ''
            ),
            'create_payment_link' => sprintf(
                'Reply YES to send a payment link for shoot #%s.',
                $shootId ?? '?'
            ),
            'update_shoot_status' => sprintf(
                'Reply YES to update shoot #%s status to %s.',
                $shootId ?? '?',
                $params['status'] ?? $params['workflow_status'] ?? '?'
            ),
            default => 'Reply YES to confirm this action.',
        };
    }
}
