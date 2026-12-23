<?php
declare(strict_types=1);

namespace Thamey\OpenId\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;

/**
 * Deletes expired revocations, for use with cron.
 */
class PurgeRevocationsCommand extends Command
{
    /**
     * @return string
     */
    public static function defaultName(): string
    {
        return 'openid purge_revocations';
    }

    /**
     * @return string
     */
    public static function getDescription(): string
    {
        return 'Delete expired OpenID session revocations.';
    }

    /**
     * @param \Cake\Console\Arguments $args Arguments.
     * @param \Cake\Console\ConsoleIo $io Console IO.
     * @return int
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        /** @var \Thamey\OpenId\Model\Table\RevocationsTable $revocations */
        $revocations = $this->fetchTable('Thamey/OpenId.Revocations');
        $io->out(sprintf('Deleted %d expired revocations.', $revocations->purge()));

        return self::CODE_SUCCESS;
    }
}
