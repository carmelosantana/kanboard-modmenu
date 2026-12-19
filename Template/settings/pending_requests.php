<?php if (! empty($requests)): ?>
    <div class="modmenu-dep modmenu-callout modmenu-dep--deprecated modmenu-requests" role="status">
        <i class="fa fa-clock-o" aria-hidden="true"></i>
        <span><strong class="modmenu-callout__label"><?= count($requests) === 1 ? t('1 change request is waiting for approval.') : t('%d change requests are waiting for approval.', count($requests)) ?></strong>
            <ul>
                <?php foreach ($requests as $request): ?>
                    <li>
                        <?= t('%s asks to change %s.', $request['requested_by'], implode(', ', $request['names'])) ?>
                        <?= $this->url->link(t('Review'), 'ChangeRequestController', 'show', ['plugin' => 'ModMenu', 'request_id' => $request['id']]) ?>
                    </li>
                <?php endforeach ?>
            </ul>
        </span>
    </div>
<?php endif ?>
