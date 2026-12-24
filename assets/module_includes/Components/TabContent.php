<div class="tab-content">
     <div id="staff" class="tab-pane fade in active">
          <?php
          /*
           * Liên hệ ảo PACE AI — đặt NGOÀI #contacts, không dùng class .contact: code chat
           * staff coi mọi `#contacts ul` / `li.contact` là staff thật (dựng lại bằng .html(''),
           * prependTo, tự click li:first, đếm online). Xử lý ở Components/PaceAi.php.
           */
          ?>
          <div class="pace-ai-entry" role="button" tabindex="0">
               <span class="pace-ai-avatar">AI<span class="pace-ai-dot"></span></span>
               <span class="pace-ai-entry-text">
                    <span class="pace-ai-entry-name"><?= _l('chat_ai_name'); ?></span>
                    <span class="pace-ai-entry-sub"><?= _l('chat_ai_subtitle'); ?></span>
               </span>
          </div>
          <div id="contacts">
               <div class="contacts-skeleton"></div>
               <ul class="chat_contacts_list">
                    <li class="contact">
                         <!-- Contacts list -->
                    </li>
               </ul>
          </div>
     </div>
     <div id="groups" class="tab-pane fade">
          <div id="groups_container">
               <div class="contacts-skeleton"></div>
               <ul class="chat_groups_list">
               </ul>
          </div>
     </div>
     <?php if (isClientsEnabled() && staffCanAccessClientsTab()) : ?>
          <div id="crm_clients" class="tab-pane fade">
               <div id="clients_container">
                    <div class="contacts-skeleton"></div>
                    <ul class="chat_clients_list">
                    </ul>
               </div>
          </div>
     <?php endif; ?>
</div>
