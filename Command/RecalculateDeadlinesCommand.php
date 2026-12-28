<?php

declare(strict_types=1);

namespace App\Bundles\pqr\Command;

use App\Bundles\pqr\Dto\PqrDeadlineMismatch;
use App\Bundles\pqr\Repository\PqrFormRepository;
use App\Bundles\pqr\Service\PqrDeadlineReviewService;
use App\Service\UserLoginService;
use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'app:pqr:recalculate-deadlines',
    description: 'Revisa la fecha de vencimiento de las PQR radicadas en un rango y corrige las que quedaron mal calculadas',
)]
final class RecalculateDeadlinesCommand extends Command
{
    public function __construct(
        private readonly PqrDeadlineReviewService $reviewService,
        private readonly PqrFormRepository $pqrFormRepository,
        private readonly UserLoginService $userLoginService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('from', InputArgument::REQUIRED, 'Fecha inicial de radicación (AAAA-MM-DD)')
            ->addArgument('to', InputArgument::REQUIRED, 'Fecha final de radicación, incluida (AAAA-MM-DD)')
            ->addOption(
                'include-review',
                null,
                InputOption::VALUE_NONE,
                'Actualiza también las que piden revisión (cambiadas desde la pantalla, con menos plazo o radicadas otro día)',
            )
            ->setHelp(
                'Antes de usarlo, configure los días no hábiles de cada año en la pantalla «Días hábiles». '.
                'Muestra las diferencias y pregunta antes de actualizar; con --no-interaction solo las muestra.',
            );
    }

    protected function interact(InputInterface $input, OutputInterface $output): void
    {
        $io = new SymfonyStyle($input, $output);

        if (!$input->getArgument('from')) {
            $input->setArgument('from', $io->ask('Fecha inicial de radicación (AAAA-MM-DD)'));
        }
        if (!$input->getArgument('to')) {
            $input->setArgument('to', $io->ask('Fecha final de radicación, incluida (AAAA-MM-DD)'));
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Recalcular la fecha de vencimiento de las PQR');

        $from = $this->parseDate((string)$input->getArgument('from'));
        $to   = $this->parseDate((string)$input->getArgument('to'));
        if (!$from || !$to || $from > $to) {
            $io->error('Indique dos fechas válidas en formato AAAA-MM-DD; la inicial no puede ser posterior a la final.');

            return Command::INVALID;
        }

        $this->userLoginService->loginUserIfNotAuthenticated();

        $review = $this->reviewService->review($from, $to);
        foreach ($review->errors as $number => $message) {
            $io->error(sprintf('No se pudo revisar la PQR %s: %s', $number, $message));
        }
        $failed = $review->errors !== [];

        if ($review->evaluated === 0) {
            $io->success('No hay PQR con fecha de vencimiento radicadas en ese rango.');

            return Command::SUCCESS;
        }

        if (!$this->checkNonWorkingDays($io, (int)$from->format('Y'), $review->lastYear)) {
            return Command::FAILURE;
        }

        $toReview  = array_filter($review->mismatches, static fn (PqrDeadlineMismatch $m): bool => $m->needsReview());
        $toCorrect = $input->getOption('include-review')
            ? $review->mismatches
            : array_filter($review->mismatches, static fn (PqrDeadlineMismatch $m): bool => !$m->needsReview());

        $io->text(sprintf(
            'PQR revisadas: %d. Con diferencia: %d, de las cuales %d piden revisión.',
            $review->evaluated,
            count($review->mismatches),
            count($toReview),
        ));

        if ($toReview && !$input->getOption('include-review')) {
            $io->section('Para revisar: no se actualizan');
            $this->printTable($io, $toReview);
            $io->text('La diferencia puede no deberse a los días no hábiles. Para actualizarlas, use --include-review.');
        }

        if (!$toCorrect) {
            $failed
                ? $io->warning('No hay fechas para actualizar, pero algunas PQR no se pudieron revisar.')
                : $io->success('No hay fechas para actualizar.');

            return $failed ? Command::FAILURE : Command::SUCCESS;
        }

        $io->section('Para actualizar');
        $this->printTable($io, $toCorrect);
        $io->note('El cálculo usa los días de respuesta configurados hoy para cada tipo. Si cambiaron después de radicar, no actualice sin revisar.');

        if (!$io->confirm(sprintf('¿Actualizar la fecha de vencimiento de %d PQR?', count($toCorrect)), false)) {
            $io->text('No se actualizó ninguna PQR.');

            return $failed ? Command::FAILURE : Command::SUCCESS;
        }

        $updated = 0;
        foreach ($toCorrect as $mismatch) {
            try {
                $this->reviewService->correct($mismatch);
                $updated++;
            } catch (Throwable $th) {
                $failed = true;
                $io->error(sprintf('No se pudo actualizar la PQR %s: %s', $mismatch->documentNumber, $th->getMessage()));
            }
        }

        $message = sprintf('PQR actualizadas: %d de %d.', $updated, count($toCorrect));
        $failed ? $io->warning($message) : $io->success($message);

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Sin los días no hábiles configurados, el recálculo daría otra vez fechas malas.
     */
    private function checkNonWorkingDays(SymfonyStyle $io, int $firstYear, int $lastYear): bool
    {
        if ($this->pqrFormRepository->findOneBy([])?->isEnabledCalendarDays()) {
            $io->note('El formulario cuenta días calendario: los días no hábiles no cambian el vencimiento.');

            return true;
        }

        $summary = $this->reviewService->summarizeNonWorkingDays($firstYear, $lastYear);
        $io->section('Días no hábiles configurados');
        $io->table(
            ['Año', 'Total', 'Domingos', 'Sábados'],
            array_map(
                static fn (int $year, array $data): array => [
                    $year,
                    $data['total'],
                    sprintf('%d de %d', $data['sundays'], $data['calendarSundays']),
                    sprintf('%d de %d', $data['saturdays'], $data['calendarSaturdays']),
                ],
                array_keys($summary),
                $summary,
            ),
        );

        $isReady = true;
        foreach ($summary as $year => $data) {
            if ($data['total'] === 0) {
                $io->error(sprintf('El año %d no tiene días no hábiles. Configúrelos en «Días hábiles» y repita el comando.', $year));
                $isReady = false;

                continue;
            }
            if ($data['sundays'] < $data['calendarSundays']) {
                $io->warning(sprintf('Al año %d le faltan domingos: los que no están se cuentan como hábiles.', $year));
            }
            if ($data['duplicates'] > 0) {
                $io->warning(sprintf('El año %d tiene %d días repetidos, que alargan el plazo de más.', $year, $data['duplicates']));
            }
        }

        if ($isReady) {
            $io->text('Los sábados que no están marcados se cuentan como hábiles: confirme que así trabaja la entidad.');
        }

        return $isReady;
    }

    /**
     * @param PqrDeadlineMismatch[] $mismatches
     */
    private function printTable(SymfonyStyle $io, array $mismatches): void
    {
        $io->table(
            ['Radicado', 'Tipo', 'Estado', 'Radicada', 'Vencimiento guardado', 'Vencimiento correcto', 'Revisar por'],
            array_map(static fn (PqrDeadlineMismatch $m): array => [
                $m->documentNumber,
                $m->type,
                $m->status,
                $m->radicatedAt,
                $m->currentDueDate,
                $m->correctDueDate,
                $m->reviewReason ?? '',
            ], $mismatches),
        );
    }

    private function parseDate(string $value): ?DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }
}
