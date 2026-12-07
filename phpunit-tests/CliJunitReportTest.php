<?php

namespace CaboLabs\Debbie\PHPUnitTests;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Integration test: runs Debbie's own CLI against its fixture test suites
 * (tests/) and verifies the generated JUnit XML report matches the totals
 * expected from those fixtures.
 */
class CliJunitReportTest extends PHPUnitTestCase
{
    private static $projectRoot;
    private static $resultsFile;
    private static \DOMDocument $xml;
    private static int $cliExitCode;

    public static function setUpBeforeClass(): void
    {
        self::$projectRoot = dirname(__DIR__);
        self::$resultsFile = self::$projectRoot . DIRECTORY_SEPARATOR . 'test-results.xml';

        if (file_exists(self::$resultsFile)) {
            unlink(self::$resultsFile);
        }

        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(
            'php cli.php tests -report=junit',
            $descriptorSpec,
            $pipes,
            self::$projectRoot
        );

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::$cliExitCode = proc_close($process);

        self::assertFileExists(self::$resultsFile, 'The CLI did not generate test-results.xml');

        $xml = new \DOMDocument();
        $xml->load(self::$resultsFile);
        self::$xml = $xml;
    }

    private function testClassCount(string $className, string $attribute): string
    {
        $suiteName = substr($className, 0, strrpos($className, '\\'));
        foreach (self::$xml->getElementsByTagName('testsuite') as $testsuite) {
            if ($testsuite->getAttribute('name') !== $suiteName) {
                continue;
            }

            $tests = 0;
            $count = 0;
            foreach ($testsuite->getElementsByTagName('testcase') as $testcase) {
                if ($testcase->getAttribute('classname') !== $className) {
                    continue;
                }

                $tests++;
                if ($attribute === 'tests'
                    || ($attribute === 'failures' && $testcase->getElementsByTagName('failure')->length > 0)
                    || ($attribute === 'errors' && $testcase->getElementsByTagName('error')->length > 0)) {
                    $count++;
                }
            }

            if ($tests > 0) {
                return (string) $count;
            }
        }

        $this->fail("Test class \"$className\" not found in suite \"$suiteName\"");
    }

    private function testSuiteAttribute(string $suiteName, string $attribute): string
    {
        foreach (self::$xml->getElementsByTagName('testsuite') as $testsuite) {
            if ($testsuite->getAttribute('name') === $suiteName) {
                return $testsuite->getAttribute($attribute);
            }
        }

        $this->fail("Test suite \"$suiteName\" not found in the generated JUnit XML");
    }

    /**
     * Verifies the CLI exit code when fixtures contain intentional failures.
     * Expect: Debbie finishes with exit code one.
     */
    public function testCliExitsWithFailureBecauseSomeFixturesAreDesignedToFail()
    {
        // Debbie's own fixtures include failures and errors on purpose,
        // so the CLI is expected to report a non-zero exit code.
        $this->assertSame(1, self::$cliExitCode);
    }

    /**
     * Verifies the overall totals produced by all fixture suites.
     * Expect: 44 tests, 8 failures, 11 errors, and no skipped tests.
     */
    public function testOverallTotalsMatchTheKnownFixtures()
    {
        $testsuites = self::$xml->getElementsByTagName('testsuites')->item(0);

        $this->assertSame('44', $testsuites->getAttribute('tests'));
        $this->assertSame('8', $testsuites->getAttribute('failures'));
        $this->assertSame('11', $testsuites->getAttribute('errors'));
        $this->assertSame('0', $testsuites->getAttribute('skipped'));
    }

    /**
     * Verifies that a suite continues reporting its cases after fatal errors.
     * Expect: the suite contains six tests, five errors, and no failures.
     */
    public function testFatalErrorWithOtherTestSuiteReportsFiveErrorsOutOfSixTests()
    {
        $className = 'tests\\fatal_error_with_other_test\\TestFatalErr';

        $this->assertSame('6', $this->testClassCount($className, 'tests'));
        $this->assertSame('0', $this->testClassCount($className, 'failures'));
        $this->assertSame('5', $this->testClassCount($className, 'errors'));
    }

    /**
     * Verifies that a fatal error in one case does not prevent sibling cases from running.
     * Expect: each case produces its own result in the report.
     */
    public function testFatalErrorWithoutOtherTestDoesNotStopSiblingCasesInTheSuite()
    {
        // The suite fatal_error_without_other_test has 3 separate test case files,
        // one of them (TestCase) has no fatal error and must still be reported.
        $this->assertSame('0', $this->testClassCount('tests\\fatal_error_without_other_test\\TestCase', 'errors'));
        $this->assertSame('1', $this->testClassCount('tests\\fatal_error_without_other_test\\TestFatalErr2', 'errors'));
        $this->assertSame('1', $this->testClassCount('tests\\fatal_error_without_other_test\\TestFatalErr3', 'errors'));
    }

    /**
     * Verifies that each case in suite1 reports its intentional failure.
     * Expect: one failure in TestCase11 and another in TestCase12.
     */
    public function testSuite1ReportsOneFailurePerCase()
    {
        $this->assertSame('5', $this->testSuiteAttribute('tests\\suite1', 'tests'));
        $this->assertSame('2', $this->testSuiteAttribute('tests\\suite1', 'failures'));
        $this->assertSame('1', $this->testClassCount('tests\\suite1\\TestCase11', 'failures'));
        $this->assertSame('1', $this->testClassCount('tests\\suite1\\TestCase12', 'failures'));
    }

    /**
     * Verifies that the successful cases in suite3 produce no negative results.
     * Expect: zero failures and zero errors in both cases.
     */
    public function testSuite3HasNoFailuresOrErrors()
    {
        $this->assertSame('0', $this->testClassCount('tests\\suite3\\TestCase31', 'failures'));
        $this->assertSame('0', $this->testClassCount('tests\\suite3\\TestCase31', 'errors'));
        $this->assertSame('0', $this->testClassCount('tests\\suite3\\TestCase32', 'failures'));
        $this->assertSame('0', $this->testClassCount('tests\\suite3\\TestCase32', 'errors'));
    }

    /**
     * Verifies the mixed results of TestCase42 in suiteLoremIpsum.
     * Expect: three tests, two failures, and one error.
     */
    public function testSuiteLoremIpsumTestCase42HasFailuresAndAnError()
    {
        $className = 'tests\\suiteLoremIpsum\\TestCase42';

        $this->assertSame('3', $this->testClassCount($className, 'tests'));
        $this->assertSame('2', $this->testClassCount($className, 'failures'));
        $this->assertSame('1', $this->testClassCount($className, 'errors'));
    }

    /**
     * Verifies the expected results of the cases in suite5.
     * Expect: two errors in TestCase51, no errors in TestCase52, and one failure in TestCase53.
     */
    public function testSuite5ReportsExpectedErrorsAndFailures()
    {
        $this->assertSame('2', $this->testClassCount('tests\\suite5\\TestCase51', 'errors'));
        $this->assertSame('0', $this->testClassCount('tests\\suite5\\TestCase52', 'failures'));
        $this->assertSame('0', $this->testClassCount('tests\\suite5\\TestCase52', 'errors'));
        $this->assertSame('1', $this->testClassCount('tests\\suite5\\TestCase53', 'failures'));
    }

}
