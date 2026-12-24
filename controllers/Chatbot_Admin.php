<?php

defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Chatbot Admin Controller
 * 
 * Admin interface for managing chatbots, training data, and viewing conversations.
 */
class Chatbot_Admin extends AdminController
{
    /**
     * Placeholder shown in place of a stored secret. Posted back unchanged, it
     * means "keep the saved value".
     */
    private const MASKED_SECRET = '••••••••';

    public function __construct()
    {
        parent::__construct();

        if (!$this->app_modules->is_active('prchat')) {
            redirect('admin');
        }

        require_once APPPATH . '../modules/prchat/neuron/autoload.php';
        $this->load->helper('prchat/prchat_chatbot_language');
        $this->load->model('Chatbot_model', 'chatbot_model');

        if (!staff_can('chatbot_support', 'prchat') && !staff_can('chatbot_manage', 'prchat')) {
            access_denied('prchat');
        }
    }

    /**
     * Check if staff has chatbot management permissions
     */
    private function requireManagePermission(): void
    {
        if (!staff_can('chatbot_manage', 'prchat')) {
            access_denied('prchat');
        }
    }

    /**
     * Main chatbot settings page (single chatbot mode).
     * Automatically creates or redirects to the default chatbot.
     */
    public function index(): void
    {
        $this->requireManagePermission();

        // Get or create the default chatbot
        $chatbot = $this->getOrCreateDefaultChatbot();

        $data['title'] = _l('chatbot_ai_chatbot');
        $data['chatbot'] = $chatbot;
        $data['leads'] = $chatbot->getLeads();

        // GDPR consent purposes for settings
        $data['consentPurposes'] = [];
        if (function_exists('is_gdpr') && is_gdpr()) {
            $this->load->model('gdpr_model');
            $data['consentPurposes'] = $this->gdpr_model->get_consent_purposes();
        }

        $data['cannedResponses'] = $this->chatbot_model->get_shared_canned_responses();
        $data['chatbot_tags'] = $this->chatbot_model->get_available_tags();
        $data['module_language_options'] = prchat_module_language_options();
        $data['lead_sources'] = $this->chatbot_model->get_lead_sources_for_select();
        $data['lead_staff_options'] = $this->chatbot_model->get_active_staff_for_select();
        $data['qa_translations'] = $this->chatbot_model->get_qa_translations_map_for_chatbot((int) $chatbot->id);

        $this->load->view('chatbots/chatbot_settings', $data);
    }

    /**
     * Get or create the default chatbot.
     */
    private function getOrCreateDefaultChatbot(): \PerfexChat\Neuron\Models\Chatbot
    {
        $chatbots = \PerfexChat\Neuron\Models\Chatbot::all();

        if (!empty($chatbots)) {
            return $chatbots[0];
        }

        // Create default chatbot
        $companyName = get_option('companyname') ?: 'Support';

        return \PerfexChat\Neuron\Models\Chatbot::create([
            'name' => $companyName . ' Assistant',
            'enabled' => 1,
            'ai_provider' => 'openai',
            'ai_model' => get_option('chatbot_default_model') ?: 'gpt-4o-mini',
            'system_prompt' => 'You are a helpful customer support assistant for ' . $companyName . '. Be friendly, professional, and concise.',
            'max_output_tokens' => 500,
            'temperature' => 0.7,
            'appearance' => [
                'primary_color' => '#007bff',
                'position' => 'bottom-right',
                'welcome_message' => 'Hi! How can I help you today?',
                'input_placeholder' => 'Type your message...',
                'intro_subtitle' => 'We typically reply within minutes',
                'display_name_mode' => 'chatbot_only',
            ],
            'context_window' => 10,
            'escalation_enabled' => 0,
            'escalation_message' => "I'll connect you with a team member who can help further.",
            'lead_fields' => [
                'email' => ['enabled' => true, 'required' => true, 'label' => 'Email'],
                'name' => ['enabled' => true, 'required' => false, 'label' => 'Name'],
            ],
            'created_by' => get_staff_user_id(),
        ]);
    }

    /**
     * Find a conversation and verify it belongs to the current chatbot.
     * Returns null if not found or chatbot_id mismatch.
     */
    private function findConversation(int $conversationId): ?\PerfexChat\Neuron\Models\ChatbotConversation
    {
        $conversation = \PerfexChat\Neuron\Models\ChatbotConversation::find($conversationId);
        if (!$conversation) {
            return null;
        }
        $chatbot = $this->getOrCreateDefaultChatbot();
        if ((int) $conversation->chatbot_id !== (int) $chatbot->id) {
            return null;
        }
        return $conversation;
    }

    /**
     * Save chatbot (create or update).
     */
    public function save(): void
    {
        $this->requireManagePermission();

        if ($this->input->post()) {
            $id = $this->input->post('id');

            $provider = chatbot_normalize_provider($this->input->post('ai_provider'));

            // The connection panel lives in this form, so the provider a
            // chatbot answers with and the credentials that provider needs are
            // written in the same submit - they cannot be saved apart and drift.
            $this->saveProviderCredentials($provider);

            // Diagnostic timing file. A hidden field carries the "off" value,
            // so an unchecked box really does switch it off.
            if ($this->input->post('chatbot_timing_log') !== null) {
                update_option(
                    \PerfexChat\Neuron\Observability\ChatbotTimeline::OPTION,
                    $this->input->post('chatbot_timing_log') === '1' ? '1' : '0'
                );
            }

            $data = [
                'name' => $this->input->post('name'),
                'enabled' => $this->input->post('enabled') ? 1 : 0,
                'ai_provider' => $provider,
                'ai_model' => $this->input->post('ai_model'),
                'system_prompt' => $this->input->post('system_prompt'),
                'max_output_tokens' => (int) $this->input->post('max_output_tokens') ?: 500,
                'temperature' => (float) $this->input->post('temperature') ?: 0.7,
                'max_messages' => $this->input->post('max_messages') ? (int) $this->input->post('max_messages') : null,
                'context_window' => (int) $this->input->post('context_window') ?: 10,
                'auto_close_timeout' => $this->input->post('auto_close_timeout') !== null ? (int) $this->input->post('auto_close_timeout') : 30,
                'capture_leads' => $this->input->post('capture_leads') ? 1 : 0,
                'lead_capture_success_message' => $this->input->post('lead_capture_success_message'),
                'escalation_enabled' => $this->input->post('escalation_enabled') ? 1 : 0,
                'escalation_message' => $this->input->post('escalation_message'),
                'escalation_keywords' => json_encode($this->parseEscalationKeywords()),
                'csat_enabled' => $this->input->post('csat_enabled') ? 1 : 0,
            ];

            // Parse appearance
            $data['appearance'] = [
                'primary_color' => $this->input->post('primary_color') ?: '#007bff',
                'header_bg_color' => $this->input->post('header_bg_color') ?: '#007bff',
                'position' => $this->input->post('position') ?: 'bottom-right',
                'distance_from_bottom' => (int) $this->input->post('distance_from_bottom') ?: 20,
                'distance_from_side' => (int) $this->input->post('distance_from_side') ?: 20,
                'icon_type' => $this->input->post('icon_type') ?: 'chat',
                'launcher_size' => $this->sanitizeLauncherSize($this->input->post('launcher_size')),
                'welcome_message' => $this->input->post('welcome_message'),
                'input_placeholder' => $this->input->post('input_placeholder'),
                'intro_subtitle' => $this->input->post('intro_subtitle'),
                'agent_avatar_url' => $this->input->post('agent_avatar_url'),
                'thinking_phrases' => $this->sanitizeThinkingPhrases($this->input->post('thinking_phrases')),
                'widget_language' => $this->input->post('widget_language') ?: 'english',
                'visitor_language_mode' => prchat_normalize_visitor_language_mode($this->input->post('visitor_language_mode')),
                'show_language_picker' => $this->input->post('show_language_picker') === '1' ? 1 : 0,
                'display_name_mode' => $this->input->post('display_name_mode') ?: 'chatbot_only',
                'gdpr_enabled' => $this->input->post('gdpr_enabled') ? 1 : 0,
                'gdpr_consent_purpose_id' => $this->input->post('gdpr_consent_purpose_id') ? (int) $this->input->post('gdpr_consent_purpose_id') : null,
                'gdpr_consent_text' => $this->input->post('gdpr_consent_text'),
                'gdpr_privacy_url' => $this->input->post('gdpr_privacy_url'),
                'proactive_enabled' => $this->input->post('proactive_enabled') ? 1 : 0,
                'proactive_delay_seconds' => (int) $this->input->post('proactive_delay_seconds') ?: 5,
                'launcher_attention_enabled' => $this->input->post('launcher_attention_enabled') ? 1 : 0,
                'launcher_icon_animation' => $this->sanitizeLauncherIconAnimation(
                    $this->input->post('launcher_icon_animation')
                ),
                'launcher_popup_enabled' => $this->input->post('launcher_popup_enabled') ? 1 : 0,
                'launcher_popup_text' => $this->input->post('launcher_popup_text'),
                'visitor_file_upload' => $this->input->post('visitor_file_upload') ? 1 : 0,
                'ai_hub_enabled' => $this->input->post('ai_hub_enabled') ? 1 : 0,
                // Điều phối lead chatbot (Chatbot_model::get_lead_intake_config)
                'lead_request_name' => trim((string) $this->input->post('lead_request_name')),
                'lead_source_id' => (int) $this->input->post('lead_source_id') ?: null,
                'lead_assigned_staff_ids' => array_values(array_filter(array_map('intval', (array) $this->input->post('lead_assigned_staff_ids')))),
            ];

            // Parse lead fields
            $data['lead_fields'] = [
                'email' => ['enabled' => true, 'required' => true, 'label' => 'Email'],
                'name' => [
                    'enabled' => (bool) $this->input->post('lead_field_name'),
                    'required' => (bool) $this->input->post('lead_field_name_required'),
                    'label' => 'Name',
                ],
                'phone' => [
                    'enabled' => (bool) $this->input->post('lead_field_phone'),
                    'required' => (bool) $this->input->post('lead_field_phone_required'),
                    'label' => 'Phone',
                ],
            ];

            if ($id) {
                // Update
                $chatbot = \PerfexChat\Neuron\Models\Chatbot::find($id);
                if ($chatbot) {
                    $activeTab = $this->input->post('active_tab');
                    if ($activeTab === 'widget') {
                        $existingAppearance = is_array($chatbot->appearance) ? $chatbot->appearance : [];
                        $languageKeys = ['widget_language', 'visitor_language_mode', 'show_language_picker'];
                        foreach ($languageKeys as $langKey) {
                            if ($this->input->post($langKey) === false) {
                                if (array_key_exists($langKey, $existingAppearance)) {
                                    $data['appearance'][$langKey] = $existingAppearance[$langKey];
                                }
                            }
                        }
                    }

                    $chatbot->update($data);
                    set_alert('success', _l('chatbot_updated_successfully'));
                }
            } else {
                // Create
                $data['created_by'] = get_staff_user_id();
                \PerfexChat\Neuron\Models\Chatbot::create($data);
                set_alert('success', _l('chatbot_created_successfully'));
            }

            // Check if form was submitted from a specific tab
            $activeTab = $this->input->post('active_tab');
            $redirectUrl = admin_url('chatbot');
            if (in_array($activeTab, ['settings', 'widget'], true)) {
                $redirectUrl .= '#' . $activeTab;
            }

            redirect($redirectUrl);
        }

        redirect(admin_url('chatbot'));
    }

    /**
     * Save allowed domains only (separate from main save to avoid overwriting other fields).
     * Accepts AJAX with domains_json or standard form with allowed_domains textarea fallback.
     */
    public function save_domains(): void
    {
        $this->requireManagePermission();

        if (!$this->input->post()) {
            redirect(admin_url('chatbot'));
            return;
        }

        $id = (int) $this->input->post('id');
        $chatbot = \PerfexChat\Neuron\Models\Chatbot::find($id);
        $isAjax = $this->input->is_ajax_request();

        if (!$chatbot) {
            if ($isAjax) {
                echo json_encode(['success' => false, 'message' => _l('chatbot_not_found')]);
                return;
            }
            redirect(admin_url('chatbot'));
            return;
        }

        // Parse domains from JSON (SPA) or textarea fallback
        $domainsJson = $this->input->post('domains_json');
        if ($domainsJson !== null) {
            $domains = json_decode($domainsJson, true);
            if (!is_array($domains)) {
                $domains = [];
            }
        } else {
            $raw = $this->input->post('allowed_domains');
            $domains = !empty($raw) ? array_filter(array_map('trim', explode("\n", $raw))) : [];
        }

        // Validate each domain
        $domainPattern = '/^(\*\.)?([a-zA-Z0-9]([a-zA-Z0-9\-]*[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$/';
        $cleaned = [];
        $invalid = [];

        foreach ($domains as $d) {
            $d = trim($d);
            if (empty($d)) continue;

            // Strip protocol, www, trailing slashes, port
            $d = preg_replace('#^https?://#', '', $d);
            $d = preg_replace('/^www\./', '', $d);
            $d = rtrim($d, '/');
            $d = preg_replace('/:\d+$/', '', $d);
            $d = strtolower($d);

            if (!preg_match($domainPattern, $d)) {
                $invalid[] = $d;
                continue;
            }

            if (!in_array($d, $cleaned)) {
                $cleaned[] = $d;
            }
        }

        if (!empty($invalid)) {
            if ($isAjax) {
                echo json_encode([
                    'success' => false,
                    'message' => _l('chatbot_invalid_domains', [implode(', ', $invalid)]),
                ]);
                return;
            }
            set_alert('warning', _l('chatbot_invalid_domains', [implode(', ', $invalid)]));
            redirect(admin_url('chatbot'));
            return;
        }

        $chatbot->update([
            'allowed_domains' => !empty($cleaned) ? $cleaned : null,
        ]);

        if ($isAjax) {
            echo json_encode(['success' => true, 'domains' => $cleaned]);
            return;
        }

        set_alert('success', _l('chatbot_updated_successfully'));
        redirect(admin_url('chatbot'));
    }

    /**
     * Delete chatbot. 
     * maybe in the feature  will add multiple chatbots this is not used for now 
     */
    public function delete(int $id): void
    {
        $this->requireManagePermission();

        $chatbot = \PerfexChat\Neuron\Models\Chatbot::find($id);

        if ($chatbot) {
            $chatbot->delete();
            set_alert('success', _l('chatbot_deleted_successfully'));
        }

        redirect(admin_url('chatbot'));
    }


    /**
     * Add training link.
     */
    public function add_training_link(): void
    {
        $this->requireManagePermission();

        if ($this->input->post()) {
            $chatbotId = (int) $this->input->post('chatbot_id');
            $url = $this->input->post('url');
            $crawlSubpages = $this->input->post('crawl_subpages') ? 1 : 0;
            $crawlDepth = $crawlSubpages ? min(3, max(1, (int) $this->input->post('crawl_depth', true) ?: 1)) : 0;

            \PerfexChat\Neuron\Models\TrainingLink::create([
                'chatbot_id' => $chatbotId,
                'url' => $url,
                'crawl_subpages' => $crawlSubpages,
                'crawl_depth' => $crawlDepth,
            ]);

            // No processing here - everything happens when clicking "Train Data"
            $message = _l('chatbot_training_link_added');
            if ($crawlSubpages) {
                $message .= _l('chatbot_subpages_discovered');
            }

            set_alert('success', $message);
            redirect(admin_url('chatbot#training'));
        }
    }

    /**
     * Delete training link.
     */
    public function delete_training_link(int $id): void
    {
        $this->requireManagePermission();

        $link = \PerfexChat\Neuron\Models\TrainingLink::find($id);
        if ($link) {
            $chatbot = \PerfexChat\Neuron\Models\Chatbot::find($link->chatbot_id);
            if ($chatbot) {
                $vectorStore = new \PerfexChat\Neuron\VectorStore\ChatbotVectorStore($chatbot);
                $subpages = $this->db->where('parent_link_id', $id)
                    ->get(db_prefix() . 'chatbot_training_links')->result();
                foreach ($subpages as $sub) {
                    $vectorStore->deleteByModel(new \PerfexChat\Neuron\Models\TrainingLink($sub));
                }
                $vectorStore->deleteByModel($link);
            }

            $this->db->where('parent_link_id', $id)->delete(db_prefix() . 'chatbot_training_links');
            $link->delete();

            set_alert('success', _l('chatbot_training_link_deleted'));
            redirect(admin_url('chatbot#training'));
        }
        redirect(admin_url('chatbot'));
    }

    /**
     * Delete all training links for a chatbot (POST only).
     */
    public function delete_all_training_links(int $chatbotId): void
    {
        $this->requireManagePermission();

        if ($this->input->method() !== 'post') {
            show_404();
            return;
        }

        $chatbot = \PerfexChat\Neuron\Models\Chatbot::find($chatbotId);
        if ($chatbot) {
            $vectorStore = new \PerfexChat\Neuron\VectorStore\ChatbotVectorStore($chatbot);
            foreach (\PerfexChat\Neuron\Models\TrainingLink::forChatbot($chatbotId) as $link) {
                $vectorStore->deleteByModel($link);
            }
        }

        $this->db->where('chatbot_id', $chatbotId)->delete(db_prefix() . 'chatbot_training_links');

        set_alert('success', _l('chatbot_all_training_links_deleted'));
        redirect(admin_url('chatbot#training'));
    }

    /**
     * Clear all training data for a chatbot (POST only).
     */
    public function clear_all_training(int $chatbotId): void
    {
        $this->requireManagePermission();

        if ($this->input->method() !== 'post') {
            show_404();
            return;
        }
        // Delete all training data from database
        foreach ($this->getTrainingTables() as $table) {
            $this->db->where('chatbot_id', $chatbotId)->delete($table);
        }

        // Delete vector store file - use same path as ChatbotVectorStore
        $vectorFile = module_dir_path('prchat', 'uploads/vectors/') . 'chatbot_' . $chatbotId . '.json';
        if (file_exists($vectorFile)) {
            unlink($vectorFile);
        }

        set_alert('success', _l('chatbot_all_training_cleared'));
        redirect(admin_url('chatbot#training'));
    }

    /**
     * Get the list of training data table names.
     */
    private function getTrainingTables(): array
    {
        return [
            db_prefix() . 'chatbot_training_links',
            db_prefix() . 'chatbot_training_qa',
            db_prefix() . 'chatbot_training_files',
        ];
    }

    /**
     * Get staff display name with fallback for empty names.
     */
    private function getStaffDisplayName(): string
    {
        $name = trim(get_staff_full_name());
        return $name !== '' ? $name : _l('chatbot_support_team_fallback');
    }

    private function parseEscalationKeywords(): array
    {
        $phrasesRaw = $this->input->post('escalation_phrases');
        $coreWordsRaw = $this->input->post('escalation_core_words');

        $phrases = array_values(array_filter(array_map('trim', explode("\n", $phrasesRaw ?? ''))));
        $coreWords = array_values(array_filter(array_map('trim', explode(',', $coreWordsRaw ?? ''))));

        return [
            'phrases' => $phrases,
            'core_words' => $coreWords,
        ];
    }

    /**
     * Remove a single training item's vectors from the store.
     */
    private function deleteItemVectors($model): void
    {
        $chatbot = \PerfexChat\Neuron\Models\Chatbot::find($model->chatbot_id);
        if ($chatbot) {
            $vectorStore = new \PerfexChat\Neuron\VectorStore\ChatbotVectorStore($chatbot);
            $vectorStore->deleteByModel($model);
        }
    }

    /**
     * Upload a training file.
     */
    public function add_training_file(): void
    {
        $this->requireManagePermission();

        if (!empty($_FILES['training_file']['name'])) {
            $chatbotId = (int) $this->input->post('chatbot_id');

            // Validate file type
            $extension = strtolower(pathinfo($_FILES['training_file']['name'], PATHINFO_EXTENSION));
            $allowed = \PerfexChat\Neuron\Models\TrainingFile::supportedExtensions();

            if (!in_array($extension, $allowed)) {
                set_alert('danger', _l('chatbot_file_invalid_type'));
                redirect(admin_url('chatbot#training'));
                return;
            }

            // Create upload directory if it doesn't exist
            $uploadDir = module_dir_path('prchat', 'uploads/training_files/');
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }

            // Generate unique filename
            $newFilename = uniqid('train_') . '.' . $extension;
            $relativePath = 'modules/prchat/uploads/training_files/' . $newFilename;
            $fullPath = FCPATH . $relativePath;

            if (move_uploaded_file($_FILES['training_file']['tmp_name'], $fullPath)) {
                $fileData = base64_encode(file_get_contents($fullPath));

                \PerfexChat\Neuron\Models\TrainingFile::create([
                    'chatbot_id' => $chatbotId,
                    'original_name' => $_FILES['training_file']['name'],
                    'file_path' => $relativePath,
                    'file_type' => $extension,
                    'file_size' => $_FILES['training_file']['size'],
                    'file_data' => $fileData,
                ]);

                set_alert('success', _l('chatbot_file_added'));
            } else {
                set_alert('danger', _l('chatbot_file_upload_failed'));
            }

            redirect(admin_url('chatbot#training'));
        }
    }

    /**
     * Delete a training file.
     */
    public function delete_training_file(int $id): void
    {
        $this->requireManagePermission();

        $file = \PerfexChat\Neuron\Models\TrainingFile::find($id);
        if ($file) {
            $this->deleteItemVectors($file);
            $file->delete();
            set_alert('success', _l('chatbot_file_deleted'));
            redirect(admin_url('chatbot#training'));
        }
        redirect(admin_url('chatbot'));
    }

    /**
     * Add training Q&A.
     */
    public function add_training_qa(): void
    {
        $this->requireManagePermission();

        if ($this->input->post()) {
            $chatbotId = (int) $this->input->post('chatbot_id');

            $qa = \PerfexChat\Neuron\Models\TrainingQA::create([
                'chatbot_id' => $chatbotId,
                'question' => $this->input->post('question'),
                'answer' => $this->input->post('answer'),
                'is_suggested' => $this->input->post('is_suggested') ? 1 : 0,
            ]);

            if ($this->input->post('translate_all_languages') && $qa) {
                try {
                    $this->chatbot_model->generate_and_store_qa_translations(
                        (int) $qa->id,
                        (string) $this->input->post('question'),
                        (string) $this->input->post('answer')
                    );
                } catch (\Throwable $e) {
                    set_alert('warning', _l('chatbot_qa_added') . ' ' . $e->getMessage());
                    redirect(admin_url('chatbot#training'));
                    return;
                }
            }

            set_alert('success', _l('chatbot_qa_added'));
            redirect(admin_url('chatbot#training'));
        }
    }

    /**
     * Bulk-update suggested-question settings (AJAX, no page reload).
     */
    public function bulk_update_training_qa_suggestions(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        $this->requireManagePermission();

        if (!$this->input->post()) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_request')]);
            return;
        }

        $chatbotId = (int) $this->input->post('chatbot_id');
        $items = $this->input->post('items');
        if (is_string($items)) {
            $items = json_decode($items, true);
        }

        if ($chatbotId <= 0 || !is_array($items)) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_request')]);
            return;
        }

        $updated = 0;
        $suggestedOrder = 0;
        $orders = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $id = (int) ($item['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $qa = \PerfexChat\Neuron\Models\TrainingQA::find($id);
            if (!$qa || (int) $qa->chatbot_id !== $chatbotId) {
                continue;
            }

            $isSuggested = !empty($item['is_suggested']);
            $order = $isSuggested ? $suggestedOrder++ : 0;

            $qa->update([
                'is_suggested' => $isSuggested ? 1 : 0,
                'suggested_order' => $order,
            ]);

            $orders[$id] = $order;
            $updated++;
        }

        echo json_encode([
            'success' => true,
            'updated' => $updated,
            'orders' => $orders,
            'message' => _l('chatbot_qa_suggestions_saved'),
        ]);
    }

    /**
     * Save per-language translations for one Q&A row (AJAX).
     */
    public function save_training_qa_translations(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        $this->requireManagePermission();

        $qaId = (int) $this->input->post('qa_id');
        $translations = $this->input->post('translations');
        if (is_string($translations)) {
            $translations = json_decode($translations, true);
        }

        $qa = \PerfexChat\Neuron\Models\TrainingQA::find($qaId);
        if (!$qa || !is_array($translations)) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_request')]);
            return;
        }

        $this->chatbot_model->save_qa_translations($qaId, $translations);

        echo json_encode([
            'success' => true,
            'message' => _l('chatbot_qa_translations_saved'),
        ]);
    }

    /**
     * Regenerate all language translations from main question/answer (AJAX).
     */
    public function regenerate_training_qa_translations(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        $this->requireManagePermission();

        $qaId = (int) $this->input->post('qa_id');
        $qa = \PerfexChat\Neuron\Models\TrainingQA::find($qaId);
        if (!$qa) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_request')]);
            return;
        }

        try {
            $translations = $this->chatbot_model->generate_and_store_qa_translations(
                $qaId,
                (string) $qa->question,
                (string) $qa->answer
            );
            echo json_encode([
                'success' => true,
                'translations' => $translations,
                'message' => _l('chatbot_qa_translations_regenerated'),
            ]);
        } catch (\Throwable $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Delete training Q&A.
     */
    public function delete_training_qa(int $id): void
    {
        $this->requireManagePermission();

        $qa = \PerfexChat\Neuron\Models\TrainingQA::find($id);
        if ($qa) {
            $this->deleteItemVectors($qa);
            $qa->delete();
            set_alert('success', _l('chatbot_qa_deleted'));
            redirect(admin_url('chatbot#training'));
        }
        redirect(admin_url('chatbot'));
    }

    /**
     * Retry a single failed training item (resets to pending).
     */
    public function retry_training_item(string $type, int $id): void
    {
        $this->requireManagePermission();

        $modelMap = [
            'link' => \PerfexChat\Neuron\Models\TrainingLink::class,
            'qa'   => \PerfexChat\Neuron\Models\TrainingQA::class,
            'file' => \PerfexChat\Neuron\Models\TrainingFile::class,
        ];

        if (!isset($modelMap[$type])) {
            set_alert('danger', 'Invalid training type');
            redirect(admin_url('chatbot#training'));
            return;
        }

        $item = $modelMap[$type]::find($id);
        if ($item) {
            $this->deleteItemVectors($item);

            $update = ['training_status' => 'pending', 'error_message' => null];
            if ($type === 'link' || $type === 'file') {
                $update['processing_status'] = 'pending';
            }

            $item->update($update);
            set_alert('success', _l('chatbot_item_reset_for_retry'));
        }

        redirect(admin_url('chatbot#training'));
    }

    /**
     * Get training progress for polling.
     */
    public function training_progress(int $id): void
    {
        $this->requireManagePermission();

        header('Content-Type: application/json');
        $file = sys_get_temp_dir() . '/prchat_training_' . $id . '.json';
        if (file_exists($file)) {
            readfile($file);
        } else {
            echo json_encode(['phase' => 'idle']);
        }
    }

    /**
     * Train the chatbot (process all pending training data).
     */
    public function run_training(int $id): void
    {
        $this->requireManagePermission();
        $this->load->helper(PR_CHAT_MODULE_NAME . '/prchat_training');

        $chatbot = \PerfexChat\Neuron\Models\Chatbot::find($id);

        if (!$chatbot) {
            prchat_training_send_json(['success' => false, 'error' => _l('chatbot_not_found'), 'error_code' => 'not_found'], 404);
            return;
        }

        // Training only embeds; the chat provider is irrelevant here. When
        // embeddings run on a self-hosted endpoint there is no key to check.
        $embedding = chatbot_resolve_embedding_config();

        if (!$embedding['custom'] && trim((string) $embedding['api_key']) === '') {
            prchat_training_send_json([
                'success' => false,
                'error'     => _l('chatbot_training_no_api_key'),
                'error_code' => 'no_api_key',
            ], 400);
            return;
        }

        set_time_limit(600);
        session_write_close();

        ob_start();

        $progressFile = sys_get_temp_dir() . '/prchat_training_' . $id . '.json';
        $writeProgress = function (array $data) use ($progressFile) {
            file_put_contents($progressFile, json_encode($data));
        };

        try {
            $agent = new \PerfexChat\Neuron\Agents\ChatbotAgent($chatbot);
            /** @var \PerfexChat\Neuron\VectorStore\ChatbotVectorStore $vectorStore */
            $vectorStore = $agent->resolveVectorStore();
            $embeddings = $agent->resolveEmbeddings();

            $writeProgress(['phase' => 'init', 'message' => _l('chatbot_starting_training')]);

            // Vector file missing but DB says items are trained — reset to pending so they get reprocessed
            if (!$vectorStore->hasDocuments()) {
                foreach ($this->getTrainingTables() as $table) {
                    $this->db->where('chatbot_id', $id)
                        ->where('training_status', 'trained')
                        ->update($table, ['training_status' => 'pending', 'error_message' => null]);
                }
            }

            // Check for embedding dimension mismatch and auto-clear if needed (only when model/embedding size actually changed)
            $currentDimensions = (int) $vectorStore->getStoredEmbeddingDimensions();
            if ($currentDimensions > 0) {
                $testEmbedding = $embeddings->embedText('test');
                $newDimensions = (int) count($testEmbedding);

                if ($newDimensions > 0 && $currentDimensions !== $newDimensions) {
                    $vectorStore->clear();

                    foreach ($this->getTrainingTables() as $table) {
                        $this->db->where('chatbot_id', $id)
                            ->update($table, ['training_status' => 'pending', 'error_message' => null]);
                    }
                }
            }

            $processed = 0;
            $processedUrls = 0;

            // Process parent links (may discover subpages)
            $parentLinks = $this->db->where('chatbot_id', $id)
                ->where('processing_status', 'pending')
                ->where('parent_link_id IS NULL', null, false)
                ->get(db_prefix() . 'chatbot_training_links')
                ->result();

            foreach ($parentLinks as $linkData) {
                $link = new \PerfexChat\Neuron\Models\TrainingLink($linkData);
                $link->process();
                $processedUrls++;
                $processed++;
                $writeProgress(['phase' => 'processing', 'message' => _l('chatbot_fetching_urls'), 'current' => $processed, 'detail' => $processedUrls . ' URLs']);
            }

            // Process discovered subpages
            $subpageLinks = $this->db->where('chatbot_id', $id)
                ->where('processing_status', 'pending')
                ->where('parent_link_id IS NOT NULL', null, false)
                ->get(db_prefix() . 'chatbot_training_links')
                ->result();
            $totalSubpages = count($subpageLinks);

            foreach ($subpageLinks as $i => $linkData) {
                $link = new \PerfexChat\Neuron\Models\TrainingLink($linkData);
                $link->process();
                $processedUrls++;
                $processed++;
                $writeProgress(['phase' => 'processing', 'message' => _l('chatbot_fetching_urls'), 'current' => $i + 1, 'total' => $totalSubpages, 'detail' => $processedUrls . ' URLs']);
            }

            // Process files
            $pendingFiles = $this->db->where('chatbot_id', $id)
                ->where('processing_status', 'pending')
                ->get(db_prefix() . 'chatbot_training_files')
                ->result();

            $totalFiles = count($pendingFiles);
            foreach ($pendingFiles as $i => $fileData) {
                $file = new \PerfexChat\Neuron\Models\TrainingFile($fileData);
                $file->process();
                $writeProgress(['phase' => 'processing', 'message' => _l('chatbot_processing_content'), 'current' => $i + 1, 'total' => $totalFiles]);
            }

            // Embedding phase
            $pending = $chatbot->getPendingTrainables();
            $totalPending = count($pending);
            $trained = 0;
            $errors = [];

            $writeProgress(['phase' => 'embedding', 'message' => _l('chatbot_generating_embeddings'), 'current' => 0, 'total' => $totalPending]);

            foreach ($pending as $item) {
                try {
                    $item->markAsTraining();

                    $doc = \PerfexChat\Neuron\Documents\ChatbotDocument::fromTrainingModel($item);
                    // Sized for the configured embedding model, not for OpenAI:
                    // a chunk longer than the model's window is truncated by
                    // the server without any error, losing most of the text.
                    $chunks = $this->chatbot_model->split_text_into_chunks(
                        $doc->content,
                        chatbot_embedding_chunk_chars(),
                        chatbot_embedding_chunk_overlap()
                    );
                    $chunkCount = count($chunks);

                    foreach ($chunks as $i => $chunk) {
                        $chunkDoc = clone $doc;
                        $chunkDoc->content = $chunk;

                        if ($chunkCount > 1) {
                            $chunkDoc->addMetadata('chunk_index', $i);
                            $chunkDoc->addMetadata('total_chunks', $chunkCount);
                        }

                        // Stored knowledge, not a query: some models mark the two
                        // differently and the provider applies the right prefix.
                        // embedPassage() is ours, not part of the vendor interface.
                        $chunkDoc->embedding = method_exists($embeddings, 'embedPassage')
                            ? $embeddings->embedPassage($chunk)
                            : $embeddings->embedText($chunk);
                        $vectorStore->addDocuments([$chunkDoc]);
                    }

                    $item->markAsTrained();
                    $trained++;
                } catch (\Throwable $e) {
                    $friendly = prchat_training_format_error($e);
                    $item->markAsFailed($friendly);
                    $errors[] = get_class($item) . " #{$item->id}: " . $friendly;
                }

                $writeProgress([
                    'phase' => 'embedding',
                    'message' => _l('chatbot_generating_embeddings'),
                    'current' => $trained + count($errors),
                    'total' => $totalPending,
                    'trained' => $trained,
                    'failed' => count($errors),
                ]);
            }

            @unlink($progressFile);

            $payload = [
                'success'         => true,
                'trained'         => $trained,
                'total_pending'   => $totalPending,
                'processed_urls'  => $processedUrls,
                'errors'          => $errors,
            ];

            if ($totalPending === 0 && $trained === 0 && empty($errors)) {
                $payload['notice'] = _l('chatbot_training_nothing_pending');
            }

            if (!empty($errors) && $trained === 0) {
                $payload['success'] = false;
                $payload['error'] = _l('chatbot_training_all_items_failed');
                $payload['error_code'] = 'items_failed';
            }

            prchat_training_send_json($payload);
        } catch (\Throwable $e) {
            @unlink($progressFile);
            log_message('error', '[prchat training] chatbot #' . $id . ': ' . $e->getMessage());
            prchat_training_send_json([
                'success'    => false,
                'error'      => prchat_training_format_error($e),
                'error_code' => 'training_exception',
            ], 500);
        }
    }

    /**
     * Save API keys (from single chatbot view).
     */
    public function save_api_keys(): void
    {
        $this->requireManagePermission();

        if ($this->input->post()) {
            $newKey = $this->input->post('chatbot_openai_api_key');
            if ($newKey && $newKey !== self::MASKED_SECRET) {
                update_option('chatbot_openai_api_key', $newKey);
            }

            // Embedding endpoint. An empty base URL means "use OpenAI", which
            // is the rollback path, so it is saved even when blank.
            update_option('chatbot_embedding_base_url', trim((string) $this->input->post('chatbot_embedding_base_url')));
            update_option('chatbot_embedding_model', trim((string) $this->input->post('chatbot_embedding_model')));
            update_option('chatbot_embedding_dimensions', trim((string) $this->input->post('chatbot_embedding_dimensions')));
            update_option('chatbot_embedding_query_prefix', (string) $this->input->post('chatbot_embedding_query_prefix'));
            update_option('chatbot_embedding_passage_prefix', (string) $this->input->post('chatbot_embedding_passage_prefix'));

            $chunk = (int) $this->input->post('chatbot_embedding_chunk_chars');
            update_option('chatbot_embedding_chunk_chars', $chunk > 0 ? $chunk : CHATBOT_DEFAULT_CHUNK_CHARS);

            // Same masking rule as the OpenAI key: an untouched field must not
            // wipe the stored secret, but an emptied one must clear it.
            $embeddingKey = (string) $this->input->post('chatbot_embedding_api_key');
            if ($embeddingKey !== self::MASKED_SECRET) {
                update_option('chatbot_embedding_api_key', $embeddingKey);
            }

            set_alert('success', _l('chatbot_api_keys_saved'));
        }

        redirect(admin_url('chatbot#api-keys'));
    }

    /**
     * Save the shared credentials of one chat provider, from the settings form.
     *
     * Keys are installation-wide, one set per provider: a second chatbot that
     * picks the same provider needs no second key. Which provider a chatbot
     * uses stays on its own row, written by save() in the same submit.
     */
    private function saveProviderCredentials(string $provider): void
    {
        // The connection fields are part of the settings form. If they are
        // absent the post came from somewhere that does not carry them, and
        // overwriting a stored key with an empty string would be destructive.
        if ($this->input->post('provider_api_key') === null
            && $this->input->post('provider_base_url') === null) {
            return;
        }

        update_option('chatbot_provider_' . $provider . '_auth_header', trim((string) $this->input->post('provider_auth_header')));
        update_option('chatbot_provider_' . $provider . '_auth_prefix', (string) $this->input->post('provider_auth_prefix'));
        // Marks the prefix as deliberately chosen, so an empty one survives.
        update_option('chatbot_provider_' . $provider . '_auth_prefix_set', '1');
        update_option('chatbot_provider_' . $provider . '_base_url', trim((string) $this->input->post('provider_base_url')));

        $key = trim((string) $this->input->post('provider_api_key'));

        // An empty box means "leave the stored key alone", never "delete it".
        // This form is submitted for unrelated edits, and a browser that
        // autofills or blanks a password field must not cost the key.
        if ($key !== '' && $key !== self::MASKED_SECRET) {
            update_option('chatbot_provider_' . $provider . '_api_key', $key);
        }
    }

    /**
     * Ask the chat provider one trivial question and report what came back.
     *
     * Reads the values in the form, so a key or a changed auth header can be
     * proven before saving - and before a visitor is the one who finds out.
     */
    public function test_provider(): void
    {
        $this->requireManagePermission();

        header('Content-Type: application/json; charset=utf-8');

        $provider = chatbot_normalize_provider((string) $this->input->post('provider'));
        $config   = chatbot_provider_config($provider);
        $model    = trim((string) $this->input->post('model'));
        $baseUrl  = trim((string) $this->input->post('base_url'));
        $key      = (string) $this->input->post('api_key');

        if ($key === self::MASKED_SECRET) {
            $key = $config['api_key'];
        }

        if (trim($key) === '') {
            echo json_encode(['success' => false, 'message' => 'No API key entered.']);
            return;
        }

        if ($config['needs_url'] && $baseUrl === '') {
            echo json_encode(['success' => false, 'message' => 'A custom provider requires a Base URL.']);
            return;
        }

        if ($model === '') {
            echo json_encode(['success' => false, 'message' => 'No model selected.']);
            return;
        }

        try {
            $overrides = ['api_key' => $key];

            if ($baseUrl !== '') {
                $overrides['base_uri'] = $baseUrl;
            }

            $authHeader = trim((string) $this->input->post('auth_header'));

            if ($authHeader !== '') {
                $overrides['auth_header'] = $authHeader;
                $overrides['auth_prefix'] = (string) $this->input->post('auth_prefix');
            }

            // Not a tight budget: a reasoning model spends tokens thinking
            // before it writes anything, and would answer with an empty
            // string that looks like a failure.
            $instance = chatbot_make_chat_provider($provider, $model, ['max_tokens' => 256], $overrides);

            $started = microtime(true);
            $reply   = $instance->chat([
                new \NeuronAI\Chat\Messages\UserMessage('Reply with one word: OK'),
            ]);
            $elapsed = round((microtime(true) - $started) * 1000);

            $text = trim((string) $reply->getContent());

            echo json_encode([
                'success' => true,
                'message' => $text === ''
                    ? sprintf(
                        'Connected: %s answered in %d ms, but with empty text. The credentials work; '
                        . 'the model may have spent the whole budget on reasoning.',
                        $model,
                        $elapsed
                    )
                    : sprintf(
                        'Connected: %s replied "%s" in %d ms.',
                        $model,
                        mb_substr($text, 0, 80),
                        $elapsed
                    ),
            ]);
        } catch (\Throwable $e) {
            echo json_encode([
                'success' => false,
                'message' => $this->shortProviderError($e),
            ]);
        }
    }

    /**
     * Guzzle puts the whole request and response in the message; keep the part
     * that says what is wrong.
     */
    private function shortProviderError(\Throwable $e): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $e->getMessage()));

        // The pattern allows escaped quotes: an API complaining about a field
        // name puts it in \"quotes\", and stopping at the first one cut the
        // sentence off exactly where it became useful.
        if (preg_match('/"message"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $message, $matches)) {
            return stripcslashes($matches[1]);
        }

        return mb_strlen($message) > 300 ? mb_substr($message, 0, 300) . '...' : $message;
    }

    /**
     * Handshake with the embeddings endpoint and report the vector width.
     *
     * Reads the values in the form so an endpoint can be checked before saving
     * - and before a retrain, which is the expensive, irreversible part. The
     * number of dimensions it reports is the one fact that proves which model
     * actually answered.
     */
    public function test_embedding(): void
    {
        $this->requireManagePermission();

        header('Content-Type: application/json; charset=utf-8');

        $baseUrl = trim((string) $this->input->post('base_url'));

        if ($baseUrl === '') {
            echo json_encode([
                'success' => false,
                'message' => 'Base URL is empty, so embeddings still go to OpenAI. Enter the URL of your own server to test it.',
            ]);
            return;
        }

        $apiKey = (string) $this->input->post('api_key');

        if ($apiKey === self::MASKED_SECRET) {
            $apiKey = (string) get_option('chatbot_embedding_api_key');
        }

        $dimensions = trim((string) $this->input->post('dimensions'));

        try {
            $provider = chatbot_make_embeddings_provider([
                'base_uri'       => $baseUrl,
                'api_key'        => $apiKey,
                'model'          => trim((string) $this->input->post('model')) ?: 'all-MiniLM-L6-v2',
                'dimensions'     => $dimensions === '' ? null : (int) $dimensions,
                'query_prefix'   => (string) $this->input->post('query_prefix'),
                'passage_prefix' => (string) $this->input->post('passage_prefix'),
            ]);

            $started = microtime(true);
            $vector  = $provider->embedText('Xin chào, đây là một câu kiểm tra.');
            $elapsed = round((microtime(true) - $started) * 1000);

            $width = count($vector);
            $stored = $this->storedEmbeddingWidth();

            $message = sprintf(
                'Connected: %d-dimension vector in %d ms. Endpoint: %s',
                $width,
                $elapsed,
                $provider->getEndpoint()
            );

            $warnings = [];

            if ($stored > 0 && $stored !== $width) {
                $warnings[] = sprintf(
                    'The indexed vectors are %d dimensions. The next Train will clear them and re-embed everything.',
                    $stored
                );
            }

            // The window, not the width, is what silently destroys quality.
            $chunk = chatbot_embedding_chunk_chars();
            $limit = $this->suggestedChunkChars($width);

            if ($limit > 0 && $chunk > $limit) {
                $warnings[] = sprintf(
                    'Chunk size is %d characters. A model of this class usually accepts about %d, '
                    . 'and anything past that is truncated silently. Consider lowering it to %d.',
                    $chunk,
                    $limit,
                    $limit
                );
            }

            echo json_encode([
                'success'    => true,
                'dimensions' => $width,
                'message'    => $message,
                'warnings'   => $warnings,
            ]);
        } catch (\Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * Width of the vectors already on disk, or 0 when nothing is indexed.
     */
    private function storedEmbeddingWidth(): int
    {
        try {
            $chatbot = $this->getOrCreateDefaultChatbot();
            $store   = new \PerfexChat\Neuron\VectorStore\ChatbotVectorStore($chatbot);

            return (int) $store->getStoredEmbeddingDimensions();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * A safe chunk size for a model of this width, or 0 when unknown.
     *
     * Width is a decent proxy for the context window among the models people
     * actually put behind this setting: 384 is the MiniLM/E5-small class with
     * a 256-512 token window, while 1024 and up (BGE-M3, Qwen3, OpenAI) take
     * thousands of tokens and need no cap.
     */
    private function suggestedChunkChars(int $width): int
    {
        if ($width <= 0 || $width >= 768) {
            return 0;
        }

        return 800;
    }

    /**
     * Live chat view for staff to respond to escalated conversations.
     * Access and actions (takeover, transfer, priority, export) use the same
     * permission: staff_can('chatbot', 'prchat'). No separate capability is checked.
     */
    public function live_chat(int $conversationId = 0): void
    {
        $chatbot = $this->getOrCreateDefaultChatbot();

        // Get all recent conversations (prioritize escalated)
        $conversations = $this->db
            ->where('chatbot_id', $chatbot->id)
            ->order_by('is_escalated', 'DESC')
            ->order_by('last_activity_at', 'DESC')
            ->limit(50)
            ->get(db_prefix() . 'chatbot_conversations')
            ->result();

        $conversations = array_map(
            fn($row) => new \PerfexChat\Neuron\Models\ChatbotConversation($row),
            $conversations
        );

        $data['title'] = _l('chatbot_live_chat_support');
        $data['chatbot'] = $chatbot;
        $data['conversations'] = $conversations;
        $data['can_delete'] = staff_can('delete', 'prchat');
        $chatbotStaffIds = \PerfexChat\Neuron\Services\PusherService::getChatbotStaffIds();
        $allStaff = $this->staff_model->get('', ['active' => 1]);
        $data['staff_members'] = array_filter($allStaff, function ($m) use ($chatbotStaffIds) {
            return in_array($m['staffid'], $chatbotStaffIds);
        });

        // Load active conversation if specified
        if ($conversationId > 0) {
            $data['active_conversation'] = $this->findConversation($conversationId);
        } elseif (!empty($conversations)) {
            // Auto-select first escalated or most recent
            foreach ($conversations as $conv) {
                if ($conv->is_escalated) {
                    $data['active_conversation'] = $conv;
                    break;
                }
            }
            if (!isset($data['active_conversation'])) {
                $data['active_conversation'] = $conversations[0];
            }
        }

        $this->load->view('chatbots/live_chat', $data);
    }

    /**
     * AJAX search for chatbot-enabled staff (for transfer select).
     * Returns JSON [{id, name, subtext}] compatible with ajaxSelectPicker.
     */
    public function ajaxSearchChatbotStaff(): void
    {
        if (!$this->input->is_ajax_request()) {
            show_404();
        }
        header('Content-Type: application/json');

        $q = $this->input->get('q') ?: '';
        $chatbotStaffIds = \PerfexChat\Neuron\Services\PusherService::getChatbotStaffIds();
        $this->load->model('prchat/Prchat_model', 'chat_model');
        echo json_encode($this->chat_model->searchStaffAjax($q, [], $chatbotStaffIds));
    }

    /**
     * Send staff reply to a conversation.
     */
    public function send_staff_reply(): void
    {
        header('Content-Type: application/json');

        if (!$this->input->post()) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_request')]);
            return;
        }

        $conversationId = (int) $this->input->post('conversation_id');
        $message = trim($this->input->post('message') ?? '');

        if (!$conversationId || !$message) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_missing_data')]);
            return;
        }

        $conversation = $this->findConversation($conversationId);

        if (!$conversation) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_conversation_not_found')]);
            return;
        }

        $staffName = get_staff_full_name();

        // Add staff message
        $staffMessage = $conversation->addMessage('assistant', $message, [
            'staff_id' => get_staff_user_id(),
            'staff_name' => $staffName,
            'is_staff' => true,
        ]);

        // Send via Pusher for instant real-time delivery to widget
        \PerfexChat\Neuron\Services\PusherService::sendStaffMessage($conversationId, $message, $staffName, get_staff_user_id());

        echo json_encode([
            'success' => true,
            'message_id' => $staffMessage->id,
            'staff_name' => $staffName,
            'time' => date('M j, g:i a'),
        ]);
    }

    /**
     * Assign conversation to current staff member (takeover).
     */
    public function assign_conversation(): void
    {
        header('Content-Type: application/json');

        $conversationId = (int) $this->input->post('conversation_id');

        if (!$conversationId) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_conversation')]);
            return;
        }

        $conversation = $this->findConversation($conversationId);

        if (!$conversation) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_conversation_not_found')]);
            return;
        }

        $staffName = $this->getStaffDisplayName();
        $staffId = get_staff_user_id();

        // Use model method for takeover
        $conversation->staffTakeover($staffId);

        // Add system message so it shows in chat history
        $joinedMsg = _l('chatbot_staff_joined', [$staffName]);
        $conversation->addMessage('system', $joinedMsg, [
            'type' => 'staff_joined',
            'staff_id' => $staffId,
            'staff_name' => $staffName,
        ]);

        // Notify visitor instantly via Pusher
        \PerfexChat\Neuron\Services\PusherService::notifyHumanTakeover($conversationId, $staffName, $staffId);

        // Notify other staff that this escalation was claimed
        \PerfexChat\Neuron\Services\PusherService::notifyStaffEscalationClaimed($conversationId, $staffName);

        echo json_encode([
            'success' => true,
            'staff_name' => $staffName,
            'status' => 'human_handling',
        ]);
    }

    /**
     * Delete a conversation.
     */
    public function delete_conversation(): void
    {
        if (!staff_can('delete', PR_CHAT_MODULE_NAME)) {
            access_denied('prchat');
        }

        header('Content-Type: application/json');

        $conversationId = (int) $this->input->post('conversation_id');

        if (!$conversationId) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_conversation')]);
            return;
        }

        $conversation = $this->findConversation($conversationId);
        if (!$conversation) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_conversation_not_found')]);
            return;
        }

        $this->chatbot_model->delete_conversation($conversationId);
        \PerfexChat\Neuron\Services\PusherService::notifyConversationDeleted($conversationId);

        echo json_encode(['success' => true]);
    }

    /**
     * End a conversation (close it with notification to visitor).
     */
    public function end_conversation(): void
    {

        header('Content-Type: application/json');

        $conversationId = (int) $this->input->post('conversation_id');

        if (!$conversationId) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_conversation')]);
            return;
        }

        $conversation = $this->findConversation($conversationId);

        if (!$conversation) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_conversation_not_found')]);
            return;
        }

        $staffId = get_staff_user_id();
        $staffName = $this->getStaffDisplayName();

        // Update conversation status to closed
        $conversation->update([
            'status' => \PerfexChat\Neuron\Models\ChatbotConversation::STATUS_CLOSED,
            'closed_at' => date('Y-m-d H:i:s'),
            'closed_by_staff_id' => $staffId,
        ]);

        // Notify visitor
        \PerfexChat\Neuron\Services\PusherService::notifyConversationClosed($conversationId, $staffName);

        // Add closing message (use same format as Pusher event for consistency)
        $closedMsg = _l('chatbot_closed_by_staff', [$staffName]);
        $conversation->addMessage('system', $closedMsg, [
            'type' => 'conversation_closed',
            'staff_id' => $staffId,
            'staff_name' => $staffName,
        ]);

        echo json_encode([
            'success' => true,
            'status' => 'closed',
        ]);
    }

    /**
     * Set priority on a conversation.
     */
    public function set_priority(): void
    {
        header('Content-Type: application/json');

        $conversationId = (int) $this->input->post('conversation_id');
        $priority = $this->input->post('priority');

        $allowed = ['low', 'medium', 'high', ''];
        if (!in_array($priority, $allowed, true)) {
            echo json_encode(['success' => false, 'error' => 'Invalid priority']);
            return;
        }

        $conversation = $this->findConversation($conversationId);
        if (!$conversation) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_conversation_not_found')]);
            return;
        }

        $this->chatbot_model->set_priority($conversationId, $priority === '' ? null : $priority);
        echo json_encode(['success' => true]);
    }

    /**
     * Transfer conversation to another staff member.
     */
    public function transfer_conversation(): void
    {
        header('Content-Type: application/json');

        $conversationId = (int) $this->input->post('conversation_id');
        $targetStaffId = (int) $this->input->post('staff_id');

        if (!$conversationId || !$targetStaffId) {
            echo json_encode(['success' => false, 'error' => 'Missing parameters']);
            return;
        }

        $conversation = $this->findConversation($conversationId);
        if (!$conversation) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_conversation_not_found')]);
            return;
        }

        $currentStaffId = get_staff_user_id();
        if ($conversation->assigned_staff_id != $currentStaffId && !is_admin()) {
            access_denied('prchat');
        }

        $targetStaffName = get_staff_full_name($targetStaffId);
        if (!$targetStaffName || trim($targetStaffName) === '') {
            $targetStaffName = 'Staff #' . $targetStaffId;
        }

        $conversation->staffTakeover($targetStaffId);

        $fromName = $this->getStaffDisplayName();
        $msg = _l('chatbot_transferred_by', [$fromName, $targetStaffName]);
        $conversation->addMessage('system', $msg, [
            'type' => 'staff_transferred',
            'from_staff_id' => get_staff_user_id(),
            'to_staff_id' => $targetStaffId,
        ]);

        \PerfexChat\Neuron\Services\PusherService::notifyHumanTakeover($conversationId, $targetStaffName, $targetStaffId);

        // Notify the staff member who received the conversation (bell + Pusher)
        \PerfexChat\Neuron\Services\PusherService::notifyStaffBell(
            [$targetStaffId],
            $conversationId,
            'chatbot_conversation_transferred_to_you'
        );

        echo json_encode([
            'success' => true,
            'staff_name' => $targetStaffName,
            'message' => _l('chatbot_conversation_transferred'),
        ]);
    }

    /**
     * Export conversation as CSV download or printable HTML page.
     */
    public function export_conversation(): void
    {
        $conversationId = (int) $this->input->get('conversation_id');
        $format = $this->input->get('format') ?: 'csv';

        $conversation = $this->findConversation($conversationId);
        if (!$conversation) {
            show_404();
            return;
        }

        $messages = $this->chatbot_model->get_messages_for_export($conversationId);
        $visitorInfo = $conversation->getVisitorInfo();
        $visitorName = $visitorInfo['name'] ?? ('Visitor #' . $conversation->id);
        $dateStr = date('Y-m-d', strtotime($conversation->created_at));

        if ($format === 'csv') {
            $this->exportConversationCsv($conversationId, $dateStr, $visitorName, $messages);
            return;
        }

        $this->exportConversationHtml($conversationId, $dateStr, $visitorName, $conversation, $messages);
    }

    /**
     * Generate CSV export for a conversation.
     */
    private function exportConversationCsv(int $id, string $dateStr, string $visitorName, array $messages): void
    {
        $filename = "conversation-{$id}-{$dateStr}.csv";
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $output = fopen('php://output', 'w');
        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($output, ['Date', 'Time', 'Role', 'Sender', 'Message']);

        foreach ($messages as $msg) {
            $role = $msg->role ?? 'unknown';
            $content = strip_tags($msg->content ?? '');
            $created = $msg->created_at ?? '';
            $metadata = json_decode($msg->metadata ?? '{}', true) ?: [];

            $sender = $role;
            if ($role === 'user') {
                $sender = $visitorName;
            } elseif ($role === 'assistant') {
                $sender = (!empty($metadata['is_staff']) && !empty($metadata['staff_name']))
                    ? $metadata['staff_name']
                    : 'AI Assistant';
            } elseif ($role === 'system') {
                $sender = 'System';
            }

            fputcsv($output, [
                date('Y-m-d', strtotime($created)),
                date('H:i:s', strtotime($created)),
                ucfirst($role),
                $sender,
                $content,
            ]);
        }

        fclose($output);
        exit;
    }

    /**
     * Generate printable HTML export for a conversation.
     */
    private function exportConversationHtml(int $id, string $dateStr, string $visitorName, $conversation, array $messages): void
    {
        header('Content-Type: text/html; charset=utf-8');

        echo '<!DOCTYPE html><html><head><meta charset="utf-8">';
        echo '<title>Conversation #' . $id . ' - ' . htmlspecialchars($visitorName) . '</title>';
        echo '<style>';
        echo 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;max-width:800px;margin:0 auto;padding:20px;color:#1a1a1a;}';
        echo '.header{border-bottom:2px solid #e5e7eb;padding-bottom:16px;margin-bottom:20px;}';
        echo '.header h1{font-size:18px;margin:0 0 8px;}';
        echo '.header .meta{color:#6b7280;font-size:13px;}';
        echo '.msg{padding:10px 0;border-bottom:1px solid #f3f4f6;}';
        echo '.msg .sender{font-weight:600;font-size:13px;}';
        echo '.msg .sender.user{color:#2563eb;}';
        echo '.msg .sender.assistant{color:#059669;}';
        echo '.msg .sender.system{color:#9ca3af;font-style:italic;}';
        echo '.msg .time{color:#9ca3af;font-size:11px;margin-left:8px;}';
        echo '.msg .content{margin-top:4px;font-size:14px;line-height:1.5;white-space:pre-wrap;}';
        echo '@media print{body{padding:0;}.no-print{display:none;}}';
        echo '</style></head><body>';
        echo '<div class="no-print" style="margin-bottom:16px;"><button onclick="window.print()" style="padding:8px 16px;background:#2563eb;color:#fff;border:none;border-radius:4px;cursor:pointer;font-size:14px;">Print / Save as PDF</button></div>';
        echo '<div class="header"><h1>Conversation #' . $id . '</h1>';
        echo '<div class="meta">Visitor: ' . htmlspecialchars($visitorName) . ' &bull; Started: ' . htmlspecialchars($conversation->created_at) . ' &bull; Status: ' . htmlspecialchars(ucfirst(str_replace('_', ' ', $conversation->status))) . '</div></div>';

        foreach ($messages as $msg) {
            $role = $msg->role ?? '';
            $content = $msg->content ?? '';
            $created = $msg->created_at ?? '';
            $metadata = json_decode($msg->metadata ?? '{}', true) ?: [];

            $sender = ucfirst($role);
            if ($role === 'user') {
                $sender = htmlspecialchars($visitorName);
            } elseif ($role === 'assistant') {
                $sender = (!empty($metadata['is_staff']) && !empty($metadata['staff_name']))
                    ? htmlspecialchars($metadata['staff_name'])
                    : 'AI Assistant';
            }

            echo '<div class="msg">';
            echo '<span class="sender ' . htmlspecialchars($role) . '">' . $sender . '</span>';
            echo '<span class="time">' . htmlspecialchars($created) . '</span>';
            echo '<div class="content">' . htmlspecialchars(strip_tags($content)) . '</div>';
            echo '</div>';
        }

        echo '</body></html>';
        exit;
    }

    /**
     * Convert conversation visitor to a CRM Lead.
     */
    public function convert_to_lead(): void
    {
        header('Content-Type: application/json');

        $conversationId = (int) $this->input->post('conversation_id');

        if (!$conversationId) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_conversation')]);
            return;
        }

        $conversation = $this->findConversation($conversationId);

        if (!$conversation) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_conversation_not_found')]);
            return;
        }

        // Check if already converted
        if ($conversation->converted_to_lead_id) {
            echo json_encode([
                'success' => false,
                'error' => _l('chatbot_already_converted_lead'),
                'lead_id' => $conversation->converted_to_lead_id,
            ]);
            return;
        }

        // Get visitor info
        $visitorInfo = $conversation->getVisitorInfo();

        $sourceId = $this->chatbot_model->get_or_create_chatbot_lead_source();
        $statusId = $this->chatbot_model->get_or_create_chatbot_lead_status();

        // Prepare lead data
        $leadData = [
            'name' => $visitorInfo['name'] ?? _l('chatbot_chatbot_visitor'),
            'email' => $visitorInfo['email'] ?? '',
            'phonenumber' => $visitorInfo['phone'] ?? '',
            'address' => '',
            'source' => $sourceId,
            'assigned' => get_staff_user_id(),
            'status' => $statusId,
            'description' => $this->chatbot_model->build_conversation_summary($conversation),
        ];

        $this->load->model('leads_model');
        $leadId = $this->leads_model->add($leadData);

        if ($leadId) {
            $conversation->setConvertedToLead($leadId);

            echo json_encode([
                'success' => true,
                'lead_id' => $leadId,
                'lead_url' => admin_url('leads/index/' . $leadId),
            ]);
        } else {
            echo json_encode(['success' => false, 'error' => _l('chatbot_failed_create_lead')]);
        }
    }

    /**
     * Convert conversation visitor to a CRM Client.
     */
    public function convert_to_client(): void
    {
        header('Content-Type: application/json');

        $conversationId = (int) $this->input->post('conversation_id');

        if (!$conversationId) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_conversation')]);
            return;
        }

        $conversation = $this->findConversation($conversationId);

        if (!$conversation) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_conversation_not_found')]);
            return;
        }

        // Check if already converted
        if ($conversation->converted_to_client_id) {
            echo json_encode([
                'success' => false,
                'error' => _l('chatbot_already_converted_client'),
                'client_id' => $conversation->converted_to_client_id,
            ]);
            return;
        }

        // Get visitor info
        $visitorInfo = $conversation->getVisitorInfo();

        // Prepare client data
        $clientData = [
            'company' => $visitorInfo['company'] ?? $visitorInfo['name'] ?? _l('chatbot_chatbot_visitor'),
            'phonenumber' => $visitorInfo['phone'] ?? '',
            'address' => $visitorInfo['address'] ?? '',
        ];

        // Prepare contact data
        $nameParts = explode(' ', trim($visitorInfo['name'] ?? ''));
        $contactData = [
            'firstname' => $nameParts[0] ?: _l('chatbot_visitor_label'),
            'lastname' => count($nameParts) > 1 ? implode(' ', array_slice($nameParts, 1)) : '',
            'email' => $visitorInfo['email'] ?? '',
            'phonenumber' => $visitorInfo['phone'] ?? '',
            'is_primary' => 1,
        ];

        $this->load->model('clients_model');

        $clientId = $this->clients_model->add($clientData);

        if ($clientId) {
            $contactData['userid'] = $clientId;
            $this->db->insert(db_prefix() . 'contacts', $contactData);

            $conversation->setConvertedToClient($clientId);

            // Link client back to lead and update lead status to "Customer"
            if ($conversation->converted_to_lead_id) {
                $this->db->where('userid', $clientId)
                    ->update(db_prefix() . 'clients', ['leadid' => $conversation->converted_to_lead_id]);

                $customerStatusId = $this->db->select('id')
                    ->where('isdefault', 1)
                    ->get(db_prefix() . 'leads_status')
                    ->row();

                if ($customerStatusId) {
                    $this->db->where('id', $conversation->converted_to_lead_id)
                        ->update(db_prefix() . 'leads', ['status' => $customerStatusId->id]);
                }
            }

            echo json_encode([
                'success' => true,
                'client_id' => $clientId,
                'client_url' => admin_url('clients/client/' . $clientId),
            ]);
        } else {
            echo json_encode(['success' => false, 'error' => _l('chatbot_failed_create_client')]);
        }
    }

    /**
     * Create a follow-up task for the conversation.
     */
    public function create_followup_task(): void
    {
        header('Content-Type: application/json');

        $conversationId = (int) $this->input->post('conversation_id');
        $taskName = $this->input->post('name');

        if (!$conversationId) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_conversation')]);
            return;
        }

        $conversation = $this->findConversation($conversationId);

        if (!$conversation) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_conversation_not_found')]);
            return;
        }

        // Get visitor info for task description
        $visitorInfo = $conversation->getVisitorInfo();

        $staffId = get_staff_user_id();

        // Prepare task data
        $taskData = [
            'name' => $taskName ?: _l('chatbot_follow_up_with_visitor'),
            'description' => $this->chatbot_model->build_conversation_summary($conversation),
            'startdate' => date('Y-m-d'),
            'duedate' => date('Y-m-d', strtotime('+1 day')),
            'priority' => 2, // Medium
            'status' => 1, // Not started
            'dateadded' => date('Y-m-d H:i:s'),
            'addedfrom' => $staffId,
        ];

        $this->load->model('tasks_model');

        $taskId = $this->tasks_model->add($taskData);

        if ($taskId) {
            $this->tasks_model->add_task_assignees(['taskid' => $taskId, 'assignee' => $staffId]);

            echo json_encode([
                'success' => true,
                'task_id' => $taskId,
                'task_url' => admin_url('tasks/view/' . $taskId),
            ]);
        } else {
            echo json_encode(['success' => false, 'error' => _l('chatbot_failed_create_task')]);
        }
    }

    // ===========================================
    // SPA API ENDPOINTS
    // ===========================================

    /**
     * Always return JSON for live_chat SPA calls; log failures to application/logs.
     */
    private function runLiveChatJsonApi(string $action, callable $handler): void
    {
        header('Content-Type: application/json; charset=utf-8');

        if (headers_sent($sentFile, $sentLine)) {
            log_message('error', "prchat live_chat API [{$action}]: headers already sent at {$sentFile}:{$sentLine}");
        }

        try {
            $payload = $handler();
            if (!is_array($payload)) {
                throw new \RuntimeException('Live chat API handler must return an array');
            }

            $payload = prchat_sanitize_utf8_recursive($payload);
            $jsonFlags = prchat_json_encode_flags();
            $json = json_encode($payload, $jsonFlags);
            if ($json === false) {
                throw new \RuntimeException('json_encode failed: ' . json_last_error_msg());
            }

            echo $json;
        } catch (\Throwable $e) {
            $this->logLiveChatApiFailure($action, $e);
            echo json_encode(
                prchat_sanitize_utf8_recursive($this->buildLiveChatApiErrorPayload($action, $e)),
                prchat_json_encode_flags()
            );
        }
    }

    private function logLiveChatApiFailure(string $action, \Throwable $e): void
    {
        $staffId = function_exists('get_staff_user_id') ? (int) get_staff_user_id() : 0;
        log_message(
            'error',
            sprintf(
                'prchat live_chat API [%s] staff=%d: %s in %s:%d',
                $action,
                $staffId,
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            )
        );
        log_message('debug', 'prchat live_chat API [' . $action . '] trace: ' . $e->getTraceAsString());
    }

    private function buildLiveChatApiErrorPayload(string $action, \Throwable $e): array
    {
        $payload = [
            'success' => false,
            'error' => _l('chatbot_load_conversations_failed'),
            'error_code' => 'server_error',
            'api_action' => $action,
        ];

        if (defined('ENVIRONMENT') && ENVIRONMENT !== 'production') {
            $payload['debug'] = [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'class' => $e::class,
            ];
        }

        return $payload;
    }

    /**
     * Get all conversations for SPA (JSON).
     * Optional: tag_id (int) to filter by tag.
     */
    public function get_conversations(): void
    {
        $this->runLiveChatJsonApi('get_conversations', function () {
            $chatbot = $this->getOrCreateDefaultChatbot();
            $tagId = $this->input->get_post('tag_id');
            $tagId = $tagId !== null && $tagId !== '' ? (int) $tagId : null;
            if ($tagId !== null && $tagId <= 0) {
                $tagId = null;
            }
            $conversations = $this->chatbot_model->get_conversations_list(
                $chatbot->id,
                get_staff_user_id(),
                100,
                $tagId
            );

            return ['success' => true, 'conversations' => $conversations];
        });
    }

    /**
     * Get available tags for conversation tagging (JSON).
     */
    public function get_available_tags(): void
    {
        $this->runLiveChatJsonApi('get_available_tags', function () {
            return [
                'success' => true,
                'tags' => $this->chatbot_model->get_available_tags(),
            ];
        });
    }

    /**
     * Add a tag to a conversation (JSON).
     */
    public function add_conversation_tag(): void
    {
        header('Content-Type: application/json');
        $conversationId = (int) $this->input->post('conversation_id');
        $tagId = (int) $this->input->post('tag_id');
        if (!$conversationId || !$tagId) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_conversation')]);
            return;
        }
        $conversation = $this->findConversation($conversationId);
        if (!$conversation) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_conversation_not_found')]);
            return;
        }
        $conversation->addTag($tagId);
        echo json_encode(['success' => true]);
    }

    /**
     * Remove a tag from a conversation (JSON).
     */
    public function remove_conversation_tag(): void
    {
        header('Content-Type: application/json');
        $conversationId = (int) $this->input->post('conversation_id');
        $tagId = (int) $this->input->post('tag_id');
        if (!$conversationId || !$tagId) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_invalid_conversation')]);
            return;
        }
        $conversation = $this->findConversation($conversationId);
        if (!$conversation) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_conversation_not_found')]);
            return;
        }
        $conversation->removeTag($tagId);
        echo json_encode(['success' => true]);
    }

    /**
     * Create tag (JSON). For chatbot settings tag management.
     */
    public function create_tag(): void
    {
        header('Content-Type: application/json');
        $this->requireManagePermission();
        $name = trim($this->input->post('name'));
        $color = trim($this->input->post('color')) ?: '#6c757d';
        if ($name === '') {
            echo json_encode(['success' => false, 'error' => _l('chatbot_tag_name_required')]);
            return;
        }
        $tag = $this->chatbot_model->create_tag($name, $color);
        echo json_encode($tag ? ['success' => true, 'tag' => $tag] : ['success' => false]);
    }

    /**
     * Update tag (JSON).
     */
    public function update_tag(): void
    {
        header('Content-Type: application/json');
        $this->requireManagePermission();
        $id = (int) $this->input->post('id');
        $name = trim($this->input->post('name'));
        $color = trim($this->input->post('color')) ?: '#6c757d';
        if (!$id || $name === '') {
            echo json_encode(['success' => false, 'error' => _l('chatbot_tag_name_required')]);
            return;
        }
        $ok = $this->chatbot_model->update_tag($id, $name, $color);
        echo json_encode(['success' => (bool) $ok]);
    }

    /**
     * Delete tag (JSON).
     */
    public function delete_tag(): void
    {
        header('Content-Type: application/json');
        $this->requireManagePermission();
        $id = (int) $this->input->post('id');
        if (!$id) {
            echo json_encode(['success' => false]);
            return;
        }
        $ok = $this->chatbot_model->delete_tag($id);
        echo json_encode(['success' => (bool) $ok]);
    }

    /**
     * Get single conversation with messages for SPA (JSON).
     */
    public function get_conversation(): void
    {
        $this->runLiveChatJsonApi('get_conversation', function () {
            $conversationId = (int) $this->input->post('conversation_id');
            if (!$conversationId) {
                return ['success' => false, 'error' => _l('chatbot_invalid_conversation')];
            }

            $conversation = $this->findConversation($conversationId);
            if (!$conversation) {
                return ['success' => false, 'error' => _l('chatbot_conversation_not_found')];
            }

            $detail = $this->chatbot_model->get_conversation_detail($conversationId, get_staff_user_id());
            if (!$detail) {
                return ['success' => false, 'error' => _l('chatbot_conversation_not_found')];
            }

            return array_merge(['success' => true], $detail);
        });
    }

    /**
     * Get canned responses for SPA (JSON).
     */
    public function get_canned_responses(): void
    {
        header('Content-Type: application/json');
        $responses = $this->chatbot_model->get_canned_responses(get_staff_user_id());
        echo json_encode(['success' => true, 'responses' => $responses]);
    }

    /**
     * Add a canned response.
     */
    public function add_canned_response(): void
    {
        if ($this->input->post()) {
            $this->chatbot_model->add_canned_response([
                'title' => $this->input->post('title'),
                'shortcut' => $this->input->post('shortcut'),
                'content' => $this->input->post('content'),
            ]);
            set_alert('success', _l('chatbot_canned_response_added'));
            redirect(admin_url('chatbot#canned-responses'));
        }
    }

    /**
     * Delete a canned response.
     */
    public function delete_canned_response(int $id): void
    {
        $this->chatbot_model->delete_canned_response($id);
        set_alert('success', _l('chatbot_canned_response_deleted'));
        redirect(admin_url('chatbot#canned-responses'));
    }

    /**
     * Add a note to a conversation (JSON).
     */
    public function add_conversation_note(): void
    {
        header('Content-Type: application/json');

        $conversationId = (int) $this->input->post('conversation_id');
        $content = trim($this->input->post('content') ?? '');

        if (!$conversationId || !$content) {
            echo json_encode(['success' => false, 'error' => _l('chatbot_missing_data')]);
            return;
        }

        $note = $this->chatbot_model->add_note($conversationId, get_staff_user_id(), $content);
        echo json_encode(['success' => true, 'note' => $note]);
    }

    /**
     * Analytics page
     */
    public function analytics()
    {
        $this->requireManagePermission();

        $this->load->model('Analytics_model', 'analytics_model');
        $dateRange = $this->input->get('date_range', true) ?: 'all';
        $tagId = $this->input->get('tag_id', true) ?: 'all';
        $data = $this->analytics_model->get_all_analytics_data($dateRange, $tagId);
        $data['title'] = _l('chatbot_analytics_title');
        $data['current_date_range'] = $dateRange;
        $data['current_tag_id'] = $tagId;
        $this->load->view('analytics/index', $data);
    }

    /**
     * Get analytics data (JSON, with optional date and tag filtering).
     */
    public function get_analytics_data(): void
    {
        header('Content-Type: application/json');
        $this->load->model('Analytics_model', 'analytics_model');
        $dateRange = $this->input->get('date_range', true);
        $tagId = $this->input->get('tag_id', true);
        echo json_encode(['success' => true, 'data' => $this->analytics_model->get_analytics_api_data($dateRange, $tagId)]);
    }

    /**
     * Get chart data for different time periods (JSON).
     */
    public function get_chart_data(): void
    {
        $this->requireManagePermission();

        header('Content-Type: application/json');
        $this->load->model('Analytics_model', 'analytics_model');
        $period = $this->input->post('period', true) ?: 30;
        $tagId = $this->input->post('tag_id', true);
        echo json_encode(['success' => true, 'data' => $this->analytics_model->get_chart_data((int) $period, $tagId)]);
    }

    /**
     * Get conversations data for the analytics table (JSON).
     */
    public function get_conversations_data(): void
    {
        $this->requireManagePermission();

        header('Content-Type: application/json');
        $this->load->model('Analytics_model', 'analytics_model');
        $dateRange = $this->input->get('date_range', true);
        $ratingFilter = $this->input->get('rating_filter', true);
        $tagId = $this->input->get('tag_id', true);
        echo json_encode(['success' => true, 'data' => $this->analytics_model->get_conversations_filtered($dateRange, $ratingFilter, $tagId)]);
    }

    private function sanitizeLauncherIconAnimation(?string $animation): string
    {
        $animation = strtolower(trim((string) $animation));
        if ($animation === 'pulse') {
            $animation = 'glow';
        }

        return in_array($animation, ['none', 'glow', 'wiggle', 'bounce'], true) ? $animation : 'none';
    }

    private function sanitizeLauncherSize(?string $size): string
    {
        $size = strtolower(trim((string) $size));

        return in_array($size, ['small', 'medium', 'large', 'xlarge'], true) ? $size : 'medium';
    }

    /**
     * Sanitize and validate thinking phrases array.
     */
    private function sanitizeThinkingPhrases($phrases): array
    {
        if (!is_array($phrases)) {
            return [];
        }

        $cleaned = [];
        foreach ($phrases as $phrase) {
            $phrase = trim($phrase);
            if (!empty($phrase)) {
                $cleaned[] = $phrase;
            }
        }

        return !empty($cleaned) ? $cleaned : [];
    }

    /**
     * Save desktop notification preference for current staff
     */
    public function save_desktop_notification_preference()
    {
        $enabled = $this->input->post('enabled');
        $staffId = get_staff_user_id();

        update_staff_meta($staffId, 'chatbot_desktop_notifications_enabled', $enabled);

        echo json_encode(['success' => true]);
    }

    /**
     * Notify widget that staff is typing.
     */
    public function staff_typing(): void
    {
        header('Content-Type: application/json');

        $conversationId = (int) $this->input->post('conversation_id');
        $isTyping = $this->input->post('typing') === '1' || $this->input->post('typing') === 'true';

        if ($conversationId > 0) {
            $staffName = get_staff_full_name(get_staff_user_id());
            \PerfexChat\Neuron\Services\PusherService::notifyStaffTyping($conversationId, $isTyping, $staffName);
        }

        echo json_encode(['success' => true]);
    }

    // =====================================================================
    // MCP Servers (tab MCP)
    // =====================================================================

    /**
     * Save the whole MCP server list (MCP tab).
     *
     * The form posts parallel arrays, one slot per row, so a row removed in
     * the browser is simply absent here and the list is rewritten wholesale.
     */
    public function save_mcp(): void
    {
        $this->requireManagePermission();

        if (!$this->input->post()) {
            redirect(admin_url('prchat/Chatbot_Admin#mcp'));
            return;
        }

        $existing = [];

        foreach (chatbot_mcp_servers() as $server) {
            $existing[$server['id']] = $server;
        }

        $ids      = (array) $this->input->post('mcp_id');
        $titles   = (array) $this->input->post('mcp_title');
        $descs    = (array) $this->input->post('mcp_description');
        $urls     = (array) $this->input->post('mcp_url');
        $sites    = (array) $this->input->post('mcp_sites');
        $timeouts = (array) $this->input->post('mcp_timeout');
        $enabled  = (array) $this->input->post('mcp_enabled');
        $hKeys    = (array) $this->input->post('mcp_header_key');
        $hValues  = (array) $this->input->post('mcp_header_value');

        $servers = [];

        foreach ($urls as $index => $url) {
            $url = trim((string) $url);

            if ($url === '') {
                continue;
            }

            $id  = trim((string) ($ids[$index] ?? ''));
            $old = $id !== '' && isset($existing[$id]) ? $existing[$id] : null;

            $servers[] = chatbot_mcp_normalize_server([
                'id'          => $id,
                'title'       => $titles[$index] ?? '',
                'description' => $descs[$index] ?? '',
                'url'         => $url,
                'sites'       => $sites[$index] ?? '',
                'timeout'     => $timeouts[$index] ?? CHATBOT_MCP_DEFAULT_TIMEOUT,
                // Unchecked checkboxes post nothing, so the row index carries
                // the flag rather than the checkbox's own position.
                'enabled'     => !empty($enabled[$index]),
                'headers'     => $this->collectMcpHeaders(
                    $hKeys[$index] ?? [],
                    $hValues[$index] ?? [],
                    $old
                ),
            ]);
        }

        chatbot_mcp_save_servers($servers);

        set_alert('success', 'Đã lưu cấu hình MCP.');
        redirect(admin_url('prchat/Chatbot_Admin#mcp'));
    }

    /**
     * Build one server's header list, keeping secrets that came back masked.
     *
     * @param mixed                    $keys
     * @param mixed                    $values
     * @param array<string, mixed>|null $old
     * @return array<int, array<string, string>>
     */
    private function collectMcpHeaders($keys, $values, ?array $old): array
    {
        $keys    = (array) $keys;
        $values  = (array) $values;
        $headers = [];

        // Previous values by header name, so a masked field can be restored.
        $previous = [];

        foreach ((array) ($old['headers'] ?? []) as $header) {
            if (isset($header['key'])) {
                $previous[strtolower((string) $header['key'])] = (string) ($header['value'] ?? '');
            }
        }

        foreach ($keys as $position => $key) {
            $key = trim((string) $key);

            if ($key === '') {
                continue;
            }

            $value = trim((string) ($values[$position] ?? ''));

            if ($value === self::MASKED_SECRET) {
                $value = $previous[strtolower($key)] ?? '';
            }

            $headers[] = ['key' => $key, 'value' => $value];
        }

        return $headers;
    }

    /**
     * Handshake with one MCP server and report what it offers.
     *
     * Reads the values in the form so a server can be checked before saving;
     * a masked header value falls back to the stored secret.
     */
    public function test_mcp(): void
    {
        $this->requireManagePermission();

        $url = trim((string) $this->input->post('url'));

        header('Content-Type: application/json; charset=utf-8');

        if ($url === '') {
            echo json_encode(['success' => false, 'message' => 'Chưa nhập URL MCP.']);
            return;
        }

        $id      = trim((string) $this->input->post('id'));
        $old     = $id !== '' ? chatbot_mcp_server($id) : null;
        $timeout = (int) $this->input->post('timeout');

        $server = chatbot_mcp_normalize_server([
            'id'      => $id,
            'url'     => $url,
            'timeout' => $timeout > 0 ? $timeout : CHATBOT_MCP_DEFAULT_TIMEOUT,
            'enabled' => true,
            'headers' => $this->collectMcpHeaders(
                $this->input->post('header_key'),
                $this->input->post('header_value'),
                $old
            ),
        ]);

        $result = $this->probeMcpServer($server);

        echo json_encode($result);
    }

    /**
     * Handshake với một MCP server, chặn mọi thứ lọt ra ngoài JSON.
     *
     * Guzzle trong application/vendor còn dùng dynamic property, PHP 8.2 coi đó
     * là deprecated. Khi ENVIRONMENT = 'development' (display_errors bật), mỗi
     * lần gọi HTTP in ra hàng chục KB cảnh báo NGAY TRƯỚC chuỗi JSON, khiến
     * trình duyệt nhận "<!DOCTYPE..." rồi báo "Request failed (HTTP 200)" —
     * status vẫn 200, chỉ là body không parse được. Nuốt phần đó ở đây và ghi
     * vào log thay vì gửi về trình duyệt.
     *
     * @param array<string, mixed> $server
     * @return array{success: bool, message: string, tools?: string[]}
     */
    private function probeMcpServer(array $server): array
    {
        ob_start();

        try {
            $result = (new \PerfexChat\Neuron\MCP\HttpConnector($server))->test();
        } catch (\Throwable $e) {
            $result = ['success' => false, 'message' => $e->getMessage()];
        }

        $stray = ob_get_clean();

        if (trim((string) $stray) !== '') {
            log_message('error', sprintf(
                'prchat MCP: %d byte dư thừa bị chặn trước JSON (xem cảnh báo PHP): %s',
                strlen($stray),
                substr(preg_replace('/\s+/', ' ', strip_tags($stray)), 0, 300)
            ));
        }

        return $result;
    }

    /**
     * Walk the whole MCP path for a given site and report each step.
     *
     * Answers the question "why did the chatbot not use my MCP data?" without
     * guessing: it shows which servers the site rules selected and the tools
     * actually resolved from each one.
     */
    public function mcp_diagnostics(): void
    {
        $this->requireManagePermission();

        header('Content-Type: application/json; charset=utf-8');

        $site  = chatbot_mcp_normalize_site((string) $this->input->post('site'));
        $steps = [];

        $steps[] = [
            'label'  => 'Site id của request',
            'ok'     => $site !== null,
            'detail' => $site !== null
                ? $site . ' — widget phải nhúng với ?site=' . $site
                : 'Trống. Các server không giới hạn site vẫn được dùng.',
        ];

        $all     = chatbot_mcp_servers();
        $matched = chatbot_mcp_servers_for_site($site);
        $names   = [];

        foreach ($matched as $server) {
            $names[] = $server['title'] !== '' ? $server['title'] : $server['url'];
        }

        $steps[] = [
            'label'  => 'Server khớp với site này',
            'ok'     => $matched !== [],
            'detail' => $matched === []
                ? sprintf(
                    'Không server nào khớp (%d server đã cấu hình). Kiểm tra ô "Bật server này".',
                    count($all)
                )
                : implode(', ', $names),
        ];

        // A header saved with an empty value is indistinguishable from no
        // header at all once it reaches the server, and that is the most
        // common cause of a 401/403 here. Report the names and whether each
        // carries a value - never the value itself.
        foreach ($matched as $server) {
            $title   = $server['title'] !== '' ? $server['title'] : $server['url'];
            $headers = (array) ($server['headers'] ?? []);
            $report  = [];
            $empty   = 0;

            foreach ($headers as $header) {
                $key   = trim((string) ($header['key'] ?? ''));
                $value = (string) ($header['value'] ?? '');

                if ($key === '') {
                    continue;
                }

                if (trim($value) === '') {
                    $empty++;
                    $report[] = $key . ': TRỐNG';
                } else {
                    $report[] = $key . ': có giá trị (' . strlen($value) . ' ký tự)';
                }
            }

            $steps[] = [
                'label'  => 'Header của "' . $title . '"',
                'ok'     => $report !== [] && $empty === 0,
                'detail' => $report === []
                    ? 'Chưa có header nào. Server yêu cầu xác thực sẽ trả 401/403.'
                    : implode(' · ', $report)
                        . ($empty > 0 ? ' — nhập lại giá trị rồi Save.' : ''),
            ];
        }

        $toolCount = 0;

        foreach ($matched as $server) {
            $result = $this->probeMcpServer($server);

            $toolNames = $result['tools'] ?? [];
            $toolCount += count($toolNames);

            $steps[] = [
                'label'  => 'Tools từ "' . ($server['title'] !== '' ? $server['title'] : $server['url']) . '"',
                'ok'     => !empty($result['success']) && $toolNames !== [],
                'detail' => empty($result['success'])
                    ? $result['message']
                    : ($toolNames === []
                        ? 'Kết nối được nhưng server không khai báo tool nào.'
                        : implode(', ', $toolNames)),
            ];
        }

        echo json_encode([
            'ready' => $toolCount > 0,
            'steps' => $steps,
        ]);
    }
}
