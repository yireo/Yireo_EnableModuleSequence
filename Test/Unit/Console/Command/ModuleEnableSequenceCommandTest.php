<?php
declare(strict_types=1);

namespace Yireo\EnableModuleSequence\Test\Unit\Console\Command;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem\Driver\File as FileDriver;
use Magento\Framework\Phrase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yireo\EnableModuleSequence\Console\Command\ModuleEnableSequenceCommand;
use Yireo\EnableModuleSequence\Test\Unit\Stub\ModuleEnableCommandStub;

class ModuleEnableSequenceCommandTest extends TestCase
{
    private const NO_FILE = 'no-file';
    private const UNREADABLE = 'unreadable';

    public function testConfigure(): void
    {
        $command = $this->createCommand([]);
        $definition = $command->getDefinition();

        $this->assertSame('module:sequence', $command->getName());
        $this->assertTrue($definition->getArgument('module')->isRequired());
        $this->assertTrue($definition->getArgument('module')->isArray());
        $this->assertTrue($definition->hasOption('dry-run'));
        $this->assertSame('d', $definition->getOption('dry-run')->getShortcut());
        $this->assertFalse($definition->getOption('dry-run')->acceptValue());
    }

    public function testResolvesNestedSequence(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester([
            'Foo_A' => $this->moduleXml('Foo_A', ['Foo_B']),
            'Foo_B' => $this->moduleXml('Foo_B', ['Foo_C']),
            'Foo_C' => $this->moduleXml('Foo_C'),
        ], $enableCommand);

        $tester->execute(['module' => ['Foo_A']], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(['Foo_C', 'Foo_B', 'Foo_A'], $enableCommand->modules);
    }

    public function testSharedDependencyIsListedOnce(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester([
            'Foo_A' => $this->moduleXml('Foo_A', ['Foo_C']),
            'Foo_B' => $this->moduleXml('Foo_B', ['Foo_C']),
            'Foo_C' => $this->moduleXml('Foo_C'),
        ], $enableCommand);

        $tester->execute(['module' => ['Foo_A', 'Foo_B']], ['interactive' => false]);

        $this->assertSame(['Foo_C', 'Foo_A', 'Foo_B'], $enableCommand->modules);
    }

    public function testRequestedModuleAlreadyCollectedAsDependencyIsListedOnce(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester([
            'Foo_A' => $this->moduleXml('Foo_A', ['Foo_B']),
            'Foo_B' => $this->moduleXml('Foo_B'),
        ], $enableCommand);

        $tester->execute(['module' => ['Foo_A', 'Foo_B']], ['interactive' => false]);

        $this->assertSame(['Foo_B', 'Foo_A'], $enableCommand->modules);
    }

    public function testCircularSequenceDoesNotRecurseEndlessly(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester([
            'Foo_A' => $this->moduleXml('Foo_A', ['Foo_B']),
            'Foo_B' => $this->moduleXml('Foo_B', ['Foo_A']),
        ], $enableCommand);

        $tester->execute(['module' => ['Foo_A']], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(['Foo_B', 'Foo_A'], $enableCommand->modules);
    }

    public function testSelfReferencingSequence(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester([
            'Foo_A' => $this->moduleXml('Foo_A', ['Foo_A']),
        ], $enableCommand);

        $tester->execute(['module' => ['Foo_A']], ['interactive' => false]);

        $this->assertSame(['Foo_A'], $enableCommand->modules);
    }

    public function testSequenceModuleNotPresentIsSkipped(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester([
            'Foo_A' => $this->moduleXml('Foo_A', ['Foo_Missing']),
        ], $enableCommand);

        $tester->execute(['module' => ['Foo_A']], ['interactive' => false]);

        $this->assertSame(['Foo_A'], $enableCommand->modules);
        $this->assertStringNotContainsString('Foo_Missing', $tester->getDisplay());
    }

    public function testRequestedModuleNotPresentWarns(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester([
            'Foo_A' => $this->moduleXml('Foo_A'),
        ], $enableCommand);

        $tester->execute(['module' => ['Foo_Missing', 'Foo_A']], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Module "Foo_Missing" is not present, skipping', $tester->getDisplay());
        $this->assertSame(['Foo_A'], $enableCommand->modules);
    }

    public function testNoModulePresentDoesNotCallModuleEnable(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester([], $enableCommand);

        $tester->execute(['module' => ['Foo_Missing']], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertNull($enableCommand->modules);
        $this->assertStringNotContainsString('Modules to be enabled', $tester->getDisplay());
    }

    public function testModuleWithoutModuleXml(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester(['Foo_A' => self::NO_FILE], $enableCommand);

        $tester->execute(['module' => ['Foo_A']], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(['Foo_A'], $enableCommand->modules);
    }

    public function testFileSystemExceptionIsIgnored(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester(['Foo_A' => self::UNREADABLE], $enableCommand);

        $tester->execute(['module' => ['Foo_A']], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(['Foo_A'], $enableCommand->modules);
    }

    #[DataProvider('getInvalidModuleXml')]
    public function testInvalidModuleXml(string $moduleXml): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester([
            'Foo_A' => $moduleXml,
            'Foo_B' => $this->moduleXml('Foo_B'),
        ], $enableCommand);

        $tester->execute(['module' => ['Foo_A']], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(['Foo_A'], $enableCommand->modules);
        $this->assertSame([], libxml_get_errors());
    }

    public static function getInvalidModuleXml(): array
    {
        return [
            'empty file' => [''],
            'malformed' => ['<config><module name="Foo_A"><sequence><module name="Foo_B">'],
            'wrong root element' => ['<foo><module name="Foo_A"><sequence><module name="Foo_B"/></sequence></module></foo>'],
            'no module node' => ['<config/>'],
            'empty sequence' => ['<config><module name="Foo_A"><sequence/></module></config>'],
            'sequence module without name' => ['<config><module name="Foo_A"><sequence><module/></sequence></module></config>'],
        ];
    }

    public function testExternalEntitiesAreNotLoaded(): void
    {
        $secretFile = tempnam(sys_get_temp_dir(), 'yireo_ems_');
        file_put_contents($secretFile, 'Foo_Secret');

        $moduleXml = '<?xml version="1.0"?><!DOCTYPE config [<!ENTITY xxe SYSTEM "file://'.$secretFile.'">]>'
            .'<config><module name="Foo_A"><sequence><module name="&xxe;"/></sequence></module></config>';

        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester([
            'Foo_A' => $moduleXml,
            'Foo_Secret' => $this->moduleXml('Foo_Secret'),
        ], $enableCommand);

        try {
            $tester->execute(['module' => ['Foo_A']], ['interactive' => false]);
        } finally {
            unlink($secretFile);
        }

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(['Foo_A'], $enableCommand->modules);
        $this->assertStringNotContainsString('Foo_Secret', $tester->getDisplay());
    }

    public function testDryRun(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester([
            'Foo_A' => $this->moduleXml('Foo_A', ['Foo_B']),
            'Foo_B' => $this->moduleXml('Foo_B'),
        ], $enableCommand);

        $tester->execute(['module' => ['Foo_A'], '--dry-run' => true], ['interactive' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString("Modules to be enabled:\n - Foo_B\n - Foo_A", $tester->getDisplay());
        $this->assertStringNotContainsString('Enable these modules?', $tester->getDisplay());
        $this->assertNull($enableCommand->modules);
    }

    public function testDryRunDoesNotRequireModuleEnable(): void
    {
        $command = $this->createCommand(['Foo_A' => $this->moduleXml('Foo_A')]);
        $application = new Application();
        $application->add($command);

        $tester = new CommandTester($command);
        $tester->execute(['module' => ['Foo_A'], '--dry-run' => true], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString(' - Foo_A', $tester->getDisplay());
        $this->assertStringNotContainsString('is not available', $tester->getDisplay());
    }

    public function testConfirmationDefaultsToYes(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester(['Foo_A' => $this->moduleXml('Foo_A')], $enableCommand);
        $tester->setInputs(['']);

        $tester->execute(['module' => ['Foo_A']], ['interactive' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Enable these modules?', $tester->getDisplay());
        $this->assertSame(['Foo_A'], $enableCommand->modules);
    }

    public function testConfirmationDeclined(): void
    {
        $enableCommand = new ModuleEnableCommandStub();
        $tester = $this->createTester(['Foo_A' => $this->moduleXml('Foo_A')], $enableCommand);
        $tester->setInputs(['no']);

        $tester->execute(['module' => ['Foo_A']], ['interactive' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Aborted, no modules were enabled', $tester->getDisplay());
        $this->assertNull($enableCommand->modules);
    }

    public function testExitCodeOfModuleEnableIsReturned(): void
    {
        $enableCommand = new ModuleEnableCommandStub(Command::FAILURE);
        $tester = $this->createTester(['Foo_A' => $this->moduleXml('Foo_A')], $enableCommand);

        $tester->execute(['module' => ['Foo_A']], ['interactive' => false]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame(['Foo_A'], $enableCommand->modules);
    }

    #[DataProvider('getFormatterTags')]
    public function testOutputIsEscaped(string $moduleName): void
    {
        $tester = $this->createTester([
            'Foo_A' => $this->moduleXml('Foo_A', [$moduleName]),
            $moduleName => self::NO_FILE,
        ], new ModuleEnableCommandStub());

        $tester->execute(['module' => [$moduleName.'_Missing', 'Foo_A'], '--dry-run' => true], ['interactive' => false]);

        $this->assertStringContainsString('Module "'.$moduleName.'_Missing" is not present', $tester->getDisplay());
        $this->assertStringContainsString(' - '.$moduleName, $tester->getDisplay());
    }

    public static function getFormatterTags(): array
    {
        return [
            'error tag' => ['<error>Foo</error>'],
            'hyperlink tag' => ['<href=https://evil.test>Foo</>'],
            'color tag' => ['<fg=red;options=blink>Foo</>'],
        ];
    }

    public function testFailsWithoutApplication(): void
    {
        $tester = new CommandTester($this->createCommand(['Foo_A' => $this->moduleXml('Foo_A')]));
        $tester->execute(['module' => ['Foo_A']], ['interactive' => false]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Command "module:enable" is not available', $tester->getDisplay());
    }

    public function testFailsWithoutModuleEnableCommand(): void
    {
        $command = $this->createCommand(['Foo_A' => $this->moduleXml('Foo_A')]);
        $application = new Application();
        $application->add($command);

        $tester = new CommandTester($command);
        $tester->execute(['module' => ['Foo_A']], ['interactive' => false]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('Command "module:enable" is not available', $tester->getDisplay());
    }

    private function createTester(array $modules, Command $enableCommand): CommandTester
    {
        $command = $this->createCommand($modules);
        $application = new Application();
        $application->add($enableCommand);
        $application->add($command);

        return new CommandTester($command);
    }

    private function createCommand(array $modules): ModuleEnableSequenceCommand
    {
        $componentRegistrar = $this->createMock(ComponentRegistrar::class);
        $componentRegistrar->method('getPath')->willReturnCallback(
            fn (string $type, string $moduleName) => array_key_exists($moduleName, $modules)
                ? '/modules/'.md5($moduleName)
                : null
        );

        $files = [];
        foreach ($modules as $moduleName => $moduleXml) {
            $files['/modules/'.md5($moduleName).'/etc/module.xml'] = $moduleXml;
        }

        $fileDriver = $this->createMock(FileDriver::class);
        $fileDriver->method('isFile')->willReturnCallback(
            fn (string $path) => isset($files[$path]) && $files[$path] !== self::NO_FILE
        );
        $fileDriver->method('fileGetContents')->willReturnCallback(
            function (string $path) use ($files) {
                if ($files[$path] === self::UNREADABLE) {
                    throw new FileSystemException(new Phrase('Unreadable'));
                }

                return $files[$path];
            }
        );

        return new ModuleEnableSequenceCommand($componentRegistrar, $fileDriver);
    }

    private function moduleXml(string $moduleName, array $sequence = []): string
    {
        $sequenceXml = '';
        foreach ($sequence as $sequenceModule) {
            $sequenceXml .= '<module name="'.htmlspecialchars($sequenceModule, ENT_XML1 | ENT_QUOTES).'"/>';
        }

        return '<?xml version="1.0"?><config><module name="'.$moduleName.'"><sequence>'
            .$sequenceXml.'</sequence></module></config>';
    }
}
