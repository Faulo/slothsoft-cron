<?php
declare(strict_types = 1);

namespace Slothsoft\Cron\Assets;

use InvalidArgumentException;
use Slothsoft\Core\IO\Writable\ChunkWriterInterface;
use Slothsoft\Core\IO\Writable\Delegates\ChunkWriterFromChunkWriterDelegate;
use Slothsoft\Cron\InstructionsParser;
use Slothsoft\Cron\Work\CronWorkManager;
use Slothsoft\Farah\FarahUrl\FarahUrl;
use Slothsoft\Farah\FarahUrl\FarahUrlArguments;
use Slothsoft\Farah\Module\Asset\AssetArguments;
use Slothsoft\Farah\Module\Asset\AssetArgumentsInterface;
use Slothsoft\Farah\Module\Asset\AssetInterface;
use Slothsoft\Farah\Module\Asset\ExecutableBuilderStrategy\ExecutableBuilderStrategyInterface;
use Slothsoft\Farah\Module\Executable\ExecutableStrategies;
use Slothsoft\Farah\Module\Executable\ResultBuilderStrategy\ChunkWriterResultBuilder;
use Slothsoft\Farah\Module\Module;

class RunBuilder implements ExecutableBuilderStrategyInterface {
    
    public function buildExecutableStrategies(AssetInterface $context, FarahUrlArguments $args, ?AssetArgumentsInterface $typedArgs = null): ExecutableStrategies {
        $reference = $typedArgs instanceof AssetArguments
            ? $typedArgs->get('ref')
            : $args->get('ref');
        if (! is_string($reference)) {
            throw new InvalidArgumentException('The /run asset requires a string ref parameter.');
        }
        
        $ref = FarahUrl::createFromReference($reference, $context->createUrl());
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $ref)) ?? '', '-');
        $fileName = $slug . '.txt';
        
        $delegate = static function () use ($reference, $ref): ChunkWriterInterface {
            // Metadata lookups use the empty default, which would resolve back to /run.
            if ($reference === '') {
                throw new InvalidArgumentException('The /run asset requires a non-empty ref parameter.');
            }
            $refWriter = Module::resolveToDOMWriter($ref);
            
            $parser = new InstructionsParser();
            $parser->fromDocument($refWriter->toDocument());
            
            $manager = new CronWorkManager(16);
            foreach ($parser->getUpdateInstructions() as $options) {
                $className = $manager->getIndexWork($options['type']);
                $manager->thenDo($className, $options);
            }
            
            return $manager;
        };
        $writer = new ChunkWriterFromChunkWriterDelegate($delegate);
        $resultBuilder = new ChunkWriterResultBuilder($writer, $fileName, isBufferable: false);
        return new ExecutableStrategies($resultBuilder);
    }
}

