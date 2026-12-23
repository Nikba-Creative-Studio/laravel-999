<?php

namespace Nikba\Nine;

use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

final class InspectCommand extends Command
{
    protected $signature = 'nine:catalog {category?} {subcategory?} {offer?} {--fresh : Refresh the cached catalog response}';

    protected $description = 'Inspect 999.md categories, subcategories, offer types or features';

    public function handle(Client $client): int
    {
        $ids = array_values(array_filter($this->arguments(), fn ($v, $k) => $k !== 'command' && $v !== null, ARRAY_FILTER_USE_BOTH));
        foreach ($ids as $id) {
            if (! ctype_digit($id) || (int) $id < 1) {
                $this->error('Expected positive integer IDs');

                return self::FAILURE;
            }
        }
        if ($this->option('fresh')) {
            $client = $client->freshCatalog();
        }
        $data = match (count($ids)) {
            0 => $client->categories(),
            1 => $client->subcategories(...$ids),
            2 => $client->offerTypes(...$ids),
            3 => $client->features(...$ids),
        };
        $this->output->writeln(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
