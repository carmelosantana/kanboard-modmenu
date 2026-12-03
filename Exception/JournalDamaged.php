<?php

namespace Kanboard\Plugin\ModMenu\Exception;

final class JournalDamaged extends ModMenuException
{
    public function __construct()
    {
        parent::__construct(t('ModMenu operation journal is damaged.'));
    }
}
