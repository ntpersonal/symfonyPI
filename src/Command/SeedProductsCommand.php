<?php

namespace App\Command;

use App\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:seed-products',
    description: 'Add exactly 12 demo products to the shop using photos in public/assets/images/products/. Dry-run by default; pass --execute to persist.',
)]
class SeedProductsCommand extends Command
{
    private const PROJECT_ROOT = __DIR__ . '/../..';
    private const CURRENCY = '$';

    // Exact category values used by the shop filter and admin form.
    private const CAT_CLOTHES = 'clothes';
    private const CAT_TOURNEMENT = 'tournement'; // "Tournament Equipment"
    private const CAT_TROPHIES = 'trophies';

    private const IMAGES_DIR = '/public/assets/images/products';
    private const UPLOAD_DIR = '/public/uploads/products';

    // [category, file, name, description, price, stock]
    private const PRODUCTS = [
        // Clothes
        [self::CAT_CLOTHES, 'product2.png', 'Running Shoes', 'Lightweight running shoes for speed and comfort on the track.', 75, 'yes'],
        [self::CAT_CLOTHES, 'product3.png', 'Raptors Jersey', 'Official Raptors team jersey for fans and players.', 35, 'yes'],
        [self::CAT_CLOTHES, 'product4.png', 'Red & Black Jersey', 'Red and black striped athletic jersey.', 35, 'yes'],
        [self::CAT_CLOTHES, 'product5.png', 'Training Shorts', 'Breathable training shorts for workouts.', 25, 'yes'],
        [self::CAT_CLOTHES, 'product8.png', 'Sport Slides', 'Comfortable slide sandals for post-game recovery.', 20, 'yes'],
        [self::CAT_CLOTHES, 'product9.png', 'Wristbands (Pair)', 'Sweat-absorbing wristbands sold as a pair.', 8, 'yes'],
        // Tournament Equipment (Equipment)
        [self::CAT_TOURNEMENT, 'product1.png', 'Match Football', 'Regulation match football for competitive play.', 40, 'yes'],
        [self::CAT_TOURNEMENT, 'product6.png', 'Goalkeeper Gloves', 'Padded goalkeeper gloves for shot-stopping grip.', 30, 'yes'],
        [self::CAT_TOURNEMENT, 'product7.png', 'Shin Guards', 'Hard-shell shin guards for impact protection.', 18, 'yes'],
        [self::CAT_TOURNEMENT, 'product10.png', 'Referee Whistle', 'Loud referee whistle for match control.', 7, 'yes'],
        [self::CAT_TOURNEMENT, 'product11.png', 'Training Football', 'Durable football for daily training sessions.', 22, 'yes'],
        [self::CAT_TOURNEMENT, 'product12.png', 'Sports Backpack', 'Spacious sports backpack for gear and kit.', 45, 'yes'],
        // Trophies & Awards
        [self::CAT_TROPHIES, 'trophy-cup.jpeg', 'Champion Cup', 'Classic trophy cup for champions and winners.', 45, 'yes'],
        [self::CAT_TROPHIES, 'medal.jpeg', 'Winner Medal', 'Winner medal with ribbon for award ceremonies.', 12, 'yes'],
        [self::CAT_TROPHIES, 'plaque.jpeg', 'Glass Award Plaque', 'Elegant glass award plaque for recognition.', 30, 'yes'],
    ];
    public function __construct(private EntityManagerInterface $em)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('execute', null, InputOption::VALUE_NONE, 'Actually persist changes. Without this flag, runs in dry-run mode.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = !$input->getOption('execute');

        $io->title($dryRun ? 'Seed Demo Products (DRY-RUN)' : 'Seed Demo Products (EXECUTE)');

        $repo = $this->em->getRepository(Product::class);
        $rows = [];
        $toPersist = [];
        $skippedExist = 0;
        $imageDir = self::PROJECT_ROOT . self::IMAGES_DIR;
        $uploadDir = self::PROJECT_ROOT . self::UPLOAD_DIR;

        foreach (self::PRODUCTS as [$category, $file, $name, $description, $price, $stock]) {
            $source = $imageDir . '/' . $file;
            if (!file_exists($source)) {
                $io->error(sprintf('  <fg=red>STOP</fg=red> %s: source image not found (%s). Aborting.', $name, $file));
                return Command::FAILURE;
            }

            $existing = $repo->findOneBy(['nameproduct' => $name]);
            if ($existing) {
                $io->text(sprintf('  <fg=yellow>SKIP</fg=yellow> %s: already exists (id #%d).', $name, $existing->getId()));
                $skippedExist++;
                continue;
            }

            $destination = $uploadDir . '/' . $file;
            if (!$dryRun && !file_exists($destination)) {
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0777, true);
                }
                copy($source, $destination);
            }

            $rows[] = [$name, $category, self::CURRENCY . $price, $file . ' → uploads/products/' . $file];

            if (!$dryRun) {
                $product = new Product();
                $product->setNameproduct($name);
                $product->setProductdescription($description);
                $product->setPriceproduct((float) $price);
                $product->setStock($stock);
                $product->setCategory($category);
                $product->setImage($file);
                $product->setDeleted(false);
                $this->em->persist($product);
                $toPersist[] = $product;
            }
        }

        if (count($rows) === 0) {
            $io->warning('No new products to seed.');
            return Command::SUCCESS;
        }

        $io->table(['Name', 'Category', 'Price', 'Image file'], $rows);

        if ($dryRun) {
            $io->info(sprintf('Dry-run complete: %d product(s) would be added. Use --execute to persist.', count($rows)));
        } else {
            if ($toPersist) {
                $this->em->flush();
                $io->success(sprintf('Seeded %d new product(s).', count($toPersist)));
            }
            if ($skippedExist > 0) {
                $io->warning(sprintf('%d product(s) skipped (already exist).', $skippedExist));
            }
        }

        return Command::SUCCESS;
    }
}

