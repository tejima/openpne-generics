<?php

namespace App\Features\Priv8SecretRoom;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** priv8: だれかの目で動くコマンド。handle の中で SecretRooms::actAs を呼び、終わったら必ずやめる */
trait SeesSecretRooms
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::execute($input, $output);
        } finally {
            SecretRooms::actAs(null);
        }
    }
}
