<?php
/**
 * Copyright (c) 2026 BluePrint3D Ltd. All rights reserved.
 *
 * Commercial Software License (EULA)
 * This software is licensed, not sold. Unauthorized reproduction, distribution,
 * reverse engineering, or sublicensing of this source code, modified or
 * unmodified, without an active license agreement from BluePrint3D Ltd
 * is strictly prohibited.
 *
 * @author    BluePrint3D Ltd <support@blueprint3d.dev>
 * @copyright 2026 BluePrint3D Ltd (Company No. 13473806)
 * @license   Commercial Proprietary EULA (See LICENSE.txt)
 */
namespace BluePrint3D\EbayIntegration\Console\Command;

use BluePrint3D\EbayIntegration\Service\OfferIdRepair;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Console\Cli;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class RepairOfferIds
 * bin/magento blueprint3d:ebay:repair-offer-ids
 */
class RepairOfferIds extends Command
{
    /**
     * @var OfferIdRepair
     */
    private $repair;

    /**
     * @var State
     */
    private $appState;

    /**
     * @param OfferIdRepair $repair
     * @param State $appState
     */
    public function __construct(OfferIdRepair $repair, State $appState)
    {
        $this->repair = $repair;
        $this->appState = $appState;
        parent::__construct();
    }

    /**
     * Command name and help.
     *
     * @return void
     */
    protected function configure()
    {
        $this->setName('blueprint3d:ebay:repair-offer-ids')
            ->setDescription('Rebuild cut-off eBay offer ID lists by reading them back from eBay. '
                . 'Nothing on eBay is changed.');
        parent::configure();
    }

    /**
     * Repair every damaged product, reporting each one.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     * @return int
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->appState->setAreaCode(Area::AREA_ADMINHTML);
        } catch (LocalizedException $e) {
            // Already set by whatever started the command; either way there is an area to run in.
            $output->writeln('', OutputInterface::VERBOSITY_DEBUG);
        }

        $products = $this->repair->findDamaged();
        if (!$products) {
            $output->writeln('No damaged eBay offer ID lists found.');
            return Cli::RETURN_SUCCESS;
        }

        $failed = 0;
        foreach ($products as $product) {
            $label = 'Product ' . $product->getId() . ' (' . $product->getSku() . ')';
            try {
                $output->writeln($label . ': restored ' . $this->repair->repair($product) . ' offer IDs.');
            } catch (\Exception $e) {
                $failed++;
                $output->writeln('<error>' . $label . ': not repaired. ' . $e->getMessage() . '</error>');
            }
        }

        return $failed ? Cli::RETURN_FAILURE : Cli::RETURN_SUCCESS;
    }
}
