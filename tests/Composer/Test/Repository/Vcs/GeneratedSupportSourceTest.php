<?php declare(strict_types=1);

/*
 * This file is part of Composer.
 *
 * (c) Nils Adermann <naderman@naderman.de>
 *     Jordi Boggiano <j.boggiano@seld.be>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Composer\Test\Repository\Vcs;

use Composer\Config;
use Composer\IO\NullIO;
use Composer\Package\AliasPackage;
use Composer\Package\CompletePackageInterface;
use Composer\Repository\VcsRepository;
use Composer\Test\TestCase;
use Composer\Util\Filesystem;

/**
 * Covers the support.source URL the drivers generate when several refs point at the same commit
 */
class GeneratedSupportSourceTest extends TestCase
{
    private const SHA = '937992d19d72b5116c3e8c4a04f960e5fa270b22';

    /** @var string */
    private $home;
    /** @var Config */
    private $config;

    protected function setUp(): void
    {
        $this->home = self::getUniqueTmpDirectory();
        $this->config = new Config(false);
        $this->config->merge([
            'config' => [
                'home' => $this->home,
                'cache-dir' => $this->home.'/cache',
                'forgejo-domains' => ['codeberg.org'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $fs = new Filesystem;
        $fs->removeDirectory($this->home);
    }

    /**
     * @dataProvider provideDriversAndTagOrders
     * @param list<string> $tags
     */
    public function testEachRefGetsItsOwnUrl(string $type, array $tags, string $tagUrl, string $branchUrl): void
    {
        $repo = $this->getRepository($type, $tags, ['name' => 'acme/repo']);

        self::assertSame([
            '1.17.0' => sprintf($tagUrl, '1.17.0'),
            '2.17.0' => sprintf($tagUrl, '2.17.0'),
            'dev-main' => sprintf($branchUrl, 'main'),
        ], $this->getSourceUrls($repo));
    }

    /**
     * @return iterable<string, array{string, list<string>, string, string}>
     */
    public static function provideDriversAndTagOrders(): iterable
    {
        $urls = [
            'github' => ['https://github.com/acme/repo/tree/%s', 'https://github.com/acme/repo/tree/%s'],
            'gitlab' => ['https://gitlab.com/acme/repo/-/tree/%s', 'https://gitlab.com/acme/repo/-/tree/%s'],
            'git-bitbucket' => ['https://bitbucket.org/acme/repo/src/'.self::SHA.'/?at=%s', 'https://bitbucket.org/acme/repo/src/'.self::SHA.'/?at=%s'],
            'forgejo' => ['https://codeberg.org/acme/repo/tag/%s', 'https://codeberg.org/acme/repo/branch/%s'],
        ];

        foreach ($urls as $type => [$tagUrl, $branchUrl]) {
            yield $type.', newest tag first' => [$type, ['2.17.0', '1.17.0'], $tagUrl, $branchUrl];
            yield $type.', oldest tag first' => [$type, ['1.17.0', '2.17.0'], $tagUrl, $branchUrl];
        }
    }

    /**
     * @dataProvider provideExplicitUrls
     */
    public function testExplicitUrlIsPreserved(string $type, string $url): void
    {
        $repo = $this->getRepository($type, ['2.17.0', '1.17.0'], ['name' => 'acme/repo', 'support' => ['source' => $url]]);

        self::assertSame(['1.17.0' => $url, '2.17.0' => $url, 'dev-main' => $url], $this->getSourceUrls($repo));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideExplicitUrls(): iterable
    {
        yield 'github, custom' => ['github', 'https://example.org/source'];
        // these are what would be generated for the first tag
        yield 'github, looks generated' => ['github', 'https://github.com/acme/repo/tree/2.17.0'];
        yield 'gitlab, looks generated' => ['gitlab', 'https://gitlab.com/acme/repo/-/tree/2.17.0'];
        yield 'git-bitbucket, looks generated' => ['git-bitbucket', 'https://bitbucket.org/acme/repo/src/'.self::SHA.'/?at=2.17.0'];
        yield 'forgejo, looks generated' => ['forgejo', 'https://codeberg.org/acme/repo/tag/2.17.0'];
    }

    public function testReleasePrefixIsKeptInUrl(): void
    {
        $repo = $this->getRepository('github', ['2.0.0', 'release-1.0.0'], ['name' => 'acme/repo']);

        self::assertSame([
            '1.0.0' => 'https://github.com/acme/repo/tree/release-1.0.0',
            '2.0.0' => 'https://github.com/acme/repo/tree/2.0.0',
            'dev-main' => 'https://github.com/acme/repo/tree/main',
        ], $this->getSourceUrls($repo));
    }

    /**
     * @dataProvider provideDirectCallUrls
     */
    public function testDirectDriverCallUsesFirstMatchingTag(string $type, string $expected): void
    {
        $repo = $this->getRepository($type, ['2.17.0', '1.17.0'], ['name' => 'acme/repo']);
        $repo->getPackages();
        $driver = $repo->getDriver();
        self::assertNotNull($driver);

        // loading the versions above must not have leaked a ref-specific URL into the info cached for the commit
        $data = $driver->getComposerInformation(self::SHA);
        self::assertIsArray($data);
        self::assertSame($expected, $data['support']['source']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideDirectCallUrls(): iterable
    {
        yield 'github' => ['github', 'https://github.com/acme/repo/tree/2.17.0'];
        yield 'gitlab' => ['gitlab', 'https://gitlab.com/acme/repo/-/tree/2.17.0'];
        yield 'git-bitbucket' => ['git-bitbucket', 'https://bitbucket.org/acme/repo/src/'.self::SHA.'/?at=2.17.0'];
        yield 'forgejo' => ['forgejo', 'https://codeberg.org/acme/repo/tag/2.17.0'];
    }

    public function testGeneratedUrlIsNotWrittenToDiskCache(): void
    {
        $this->getRepository('github', ['2.17.0', '1.17.0'], ['name' => 'acme/repo'])->getPackages();

        $cached = file_get_contents($this->config->get('cache-repo-dir').'/github.com/acme/repo/'.self::SHA);
        self::assertIsString($cached);
        self::assertSame(['name' => 'acme/repo', 'time' => '2024-01-01T00:00:00+00:00'], json_decode($cached, true));
    }

    /**
     * @param list<string> $tags tag names in the order the API returns them, all pointing at the same commit as the main branch
     * @param array<string, mixed> $composer
     */
    private function getRepository(string $type, array $tags, array $composer): VcsRepository
    {
        $date = '2024-01-01T00:00:00+00:00';
        $composerJson = (string) json_encode($composer);
        $contents = ['encoding' => 'base64', 'content' => base64_encode($composerJson)];
        $metadataRequests = [];

        switch ($type) {
            case 'github':
                $url = 'https://github.com/acme/repo';
                $api = 'https://api.github.com/repos/acme/repo';
                $commit = ['commit' => ['committer' => ['date' => $date]]];
                $rootRequests = [
                    [$api, ['default_branch' => 'main', 'owner' => ['login' => 'acme'], 'name' => 'repo']],
                    [$api.'/contents/composer.json?ref=main', $contents],
                    [$api.'/commits/main', $commit],
                ];
                $tagsRequest = [$api.'/tags?per_page=100', array_map(static function (string $tag): array {
                    return ['name' => $tag, 'commit' => ['sha' => self::SHA]];
                }, $tags)];
                $branchesRequest = [$api.'/git/refs/heads?per_page=100', [['ref' => 'refs/heads/main', 'object' => ['sha' => self::SHA]]]];
                $metadataRequests = [
                    [$api.'/contents/.github/FUNDING.yml', ['encoding' => 'base64', 'content' => base64_encode('custom: https://example.com')]],
                ];
                $commitRequests = [
                    [$api.'/contents/composer.json?ref='.self::SHA, $contents],
                    [$api.'/commits/'.self::SHA, $commit],
                ];
                break;
            case 'gitlab':
                $url = 'https://gitlab.com/acme/repo';
                $api = 'https://gitlab.com/api/v4/projects/acme%2Frepo';
                $commit = ['id' => self::SHA, 'committed_date' => $date];
                $fileRequest = [$api.'/repository/files/composer%2Ejson/raw?ref='.self::SHA, $composerJson];
                $rootRequests = [
                    [$api, [
                        'default_branch' => 'main',
                        'visibility' => 'public',
                        'http_url_to_repo' => $url.'.git',
                        'web_url' => $url,
                    ]],
                    // always fetched first to resolve main to a commit
                    [$api.'/repository/branches?per_page=100', [['name' => 'main', 'commit' => $commit]]],
                    $fileRequest,
                ];
                $tagsRequest = [$api.'/repository/tags?per_page=100', array_map(static function (string $tag) use ($commit): array {
                    return ['name' => $tag, 'commit' => $commit];
                }, $tags)];
                $branchesRequest = null;
                $commitRequests = [$fileRequest];
                break;
            case 'git-bitbucket':
                $url = 'https://bitbucket.org/acme/repo';
                $api = 'https://api.bitbucket.org/2.0/repositories/acme/repo';
                $rootRequests = [
                    [$api.'?fields=-project%2C-owner', [
                        'mainbranch' => ['name' => 'main'],
                        'scm' => 'git',
                        'website' => '',
                        'has_issues' => false,
                        'links' => [
                            'branches' => ['href' => $api.'/refs/branches'],
                            'tags' => ['href' => $api.'/refs/tags'],
                            'clone' => [['href' => $url.'.git', 'name' => 'https']],
                            'html' => ['href' => $url],
                        ],
                    ]],
                    [$api.'/src/main/composer.json', $composerJson],
                    [$api.'/commit/main?fields=date', ['date' => $date]],
                ];
                $tagsRequest = [$api.'/refs/tags?pagelen=100&fields=values.name%2Cvalues.target.hash%2Cnext&sort=-target.date', [
                    'values' => array_map(static function (string $tag): array {
                        return ['name' => $tag, 'target' => ['hash' => self::SHA]];
                    }, $tags),
                ]];
                $branchesRequest = [$api.'/refs/branches?pagelen=100&fields=values.name%2Cvalues.target.hash%2Cvalues.heads%2Cnext&sort=-target.date', [
                    'values' => [['name' => 'main', 'target' => ['hash' => self::SHA]]],
                ]];
                $commitRequests = [
                    [$api.'/src/'.self::SHA.'/composer.json', $composerJson],
                    [$api.'/commit/'.self::SHA.'?fields=date', ['date' => $date]],
                ];
                break;
            case 'forgejo':
                $url = 'https://codeberg.org/acme/repo';
                $api = 'https://codeberg.org/api/v1/repos/acme/repo';
                $commit = ['commit' => ['committer' => ['date' => $date]]];
                $rootRequests = [
                    [$api, [
                        'default_branch' => 'main',
                        'has_issues' => false,
                        'archived' => false,
                        'private' => false,
                        'html_url' => $url,
                        'ssh_url' => 'git@codeberg.org:acme/repo.git',
                        'clone_url' => $url.'.git',
                    ]],
                    [$api.'/contents/composer.json?ref=main', $contents],
                    [$api.'/git/commits/main?verification=false&files=false', $commit],
                ];
                $tagsRequest = [$api.'/tags?per_page=100', array_map(static function (string $tag): array {
                    return ['name' => $tag, 'commit' => ['sha' => self::SHA]];
                }, $tags)];
                $branchesRequest = [$api.'/branches?per_page=100', [['name' => 'main', 'commit' => ['id' => self::SHA]]]];
                $commitRequests = [
                    [$api.'/contents/composer.json?ref='.self::SHA, $contents],
                    [$api.'/git/commits/'.self::SHA.'?verification=false&files=false', $commit],
                ];
                break;
            default:
                throw new \LogicException('Unknown driver type '.$type);
        }

        // generating a URL for the root identifier looks up the refs right away, otherwise they are fetched when iterating over them
        $root = self::toExpectations($rootRequests);
        $refTags = self::toExpectations([$tagsRequest]);
        $refBranches = self::toExpectations([$branchesRequest]);
        $metadata = self::toExpectations($metadataRequests);
        $commits = self::toExpectations($commitRequests);
        $expectations = isset($composer['support'])
            ? array_merge($root, $metadata, $refTags, $commits, $refBranches)
            : array_merge($root, $refTags, $refBranches, $metadata, $commits);

        $io = new NullIO();
        $httpDownloader = $this->getHttpDownloaderMock($io, $this->config);
        // strict, and the commit is only requested once, so any request made per version makes the test fail
        $httpDownloader->expects($expectations, true);

        return new VcsRepository(['url' => $url, 'type' => $type], $io, $this->config, $httpDownloader, null, $this->getProcessExecutorMock());
    }

    /**
     * @param list<array{non-empty-string, string|array<mixed>}|null> $requests URLs and their response bodies
     * @return list<array{url: non-empty-string, body: string}>
     */
    private static function toExpectations(array $requests): array
    {
        $expectations = [];
        foreach ($requests as $request) {
            if (null !== $request) {
                $expectations[] = ['url' => $request[0], 'body' => is_string($request[1]) ? $request[1] : (string) json_encode($request[1])];
            }
        }

        return $expectations;
    }

    /**
     * @return array<string, string|null> support.source URLs indexed by version
     */
    private function getSourceUrls(VcsRepository $repo): array
    {
        $urls = [];
        foreach ($repo->getPackages() as $package) {
            if ($package instanceof AliasPackage) {
                continue;
            }
            self::assertInstanceOf(CompletePackageInterface::class, $package);
            $urls[$package->getPrettyVersion()] = $package->getSupport()['source'] ?? null;
        }
        ksort($urls);

        return $urls;
    }
}
