<?php

use Baijunyao\LaravelScoutElasticsearch\ElasticsearchServiceProvider;
use Baijunyao\LaravelScoutElasticsearch\Engine\ElasticsearchEngine;
use Elasticsearch\Client;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\LazyCollection;
use Laravel\Scout\Builder;
use Laravel\Scout\EngineManager;
use Laravel\Scout\ScoutServiceProvider;
use Laravel\Scout\Searchable;
use Orchestra\Testbench\TestCase;

class ElasticsearchEngineTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [ScoutServiceProvider::class, ElasticsearchServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $app['config']->set('scout.driver', 'elasticsearch');
        $app['config']->set('scout.elasticsearch.prefix', 'test_');
    }

    private function engine($client)
    {
        $engine = new class($client) extends ElasticsearchEngine {
            public function __construct($client)
            {
                $this->elastic = $client;
            }
        };

        $this->app->make(EngineManager::class)->extend('elasticsearch', function () use ($engine) {
            return $engine;
        });

        return $engine;
    }

    private function results()
    {
        return ['hits' => ['total' => 2, 'hits' => [['_id' => '2'], ['_id' => '1']]]];
    }

    public function test_provider_registers_the_engine_and_default_configuration(): void
    {
        $this->assertSame('127.0.0.1', config('scout.elasticsearch.host'));
        $this->assertInstanceOf(ElasticsearchEngine::class, $this->app->make(EngineManager::class)->engine());
    }

    public function test_search_translates_scout_11_constraints(): void
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('search')->once()->with(Mockery::on(function ($params) {
            $this->assertSame('test_articles', $params['index']);
            $this->assertSame([
                ['query_string' => ['query' => '中文']],
                ['match_phrase' => ['status' => 'published']],
                ['range' => ['score' => ['gte' => 10]]],
                ['bool' => ['must_not' => [['match_phrase' => ['author_id' => 3]]]]],
                ['terms' => ['category_id' => [1, 2]]],
                ['bool' => ['must_not' => [['terms' => ['id' => [9]]]]]],
            ], $params['body']['query']['bool']['must']);
            $this->assertSame([['id' => 'desc']], $params['body']['sort']);
            $this->assertSame(5, $params['body']['size']);

            return true;
        }))->andReturn(['hits' => ['total' => ['value' => 2], 'hits' => []]]);
        $this->engine($client);

        $result = SearchableArticle::search('中+文')->where('status', 'published')
            ->where('score', '>=', 10)->where('author_id', '!=', 3)
            ->whereIn('category_id', [1, 2])->whereNotIn('id', [9])
            ->orderBy('id', 'desc')->take(5)->raw();

        $this->assertSame(2, $result['hits']['total']);
    }

    public function test_legacy_where_shape_is_preserved(): void
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('search')->once()->with(Mockery::on(function ($params) {
            $this->assertSame([
                ['query_string' => ['query' => 'test']],
                ['match_phrase' => ['status' => 'published']],
                ['terms' => ['id' => [1, 2]]],
            ], $params['body']['query']['bool']['must']);

            return true;
        }))->andReturn($this->results());
        $engine = $this->engine($client);
        $builder = new Builder(new SearchableArticle, 'test');
        $builder->wheres = ['status' => 'published', 'id' => [1, 2]];

        $engine->search($builder);
    }

    public function test_unsupported_operator_is_rejected(): void
    {
        $this->engine(Mockery::mock(Client::class));
        $this->expectException(InvalidArgumentException::class);

        SearchableArticle::search('test')->where('title', 'like', '%test%')->raw();
    }

    public function test_index_commands_use_the_configured_prefix(): void
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('indices->create')->once()->with(['index' => 'test_articles'])->andReturn([]);
        $client->shouldReceive('indices->delete')->once()->with(['index' => 'test_articles'])->andReturn([]);
        $this->engine($client);

        $this->artisan('scout:index', ['name' => 'articles'])->assertSuccessful();
        $this->artisan('scout:delete-index', ['name' => 'articles'])->assertSuccessful();
    }

    public function test_create_index_passes_elasticsearch_options(): void
    {
        $options = ['settings' => ['number_of_shards' => 1]];
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('indices->create')->once()->with([
            'index' => 'test_articles', 'body' => $options,
        ])->andReturn(['acknowledged' => true]);

        $this->assertSame(['acknowledged' => true], $this->engine($client)->createIndex('articles', $options));
    }

    public function test_cursor_defers_hydration_and_preserves_search_order(): void
    {
        Schema::create('articles', function (Blueprint $table) {
            $table->id();
            $table->string('title');
        });
        DB::table('articles')->insert([['id' => 1, 'title' => 'one'], ['id' => 2, 'title' => 'two']]);
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('search')->once()->andReturn($this->results());
        $this->engine($client);
        DB::enableQueryLog();

        $cursor = SearchableArticle::search('test')->cursor();

        $this->assertInstanceOf(LazyCollection::class, $cursor);
        $this->assertCount(0, DB::getQueryLog());
        $this->assertSame([2, 1], $cursor->pluck('id')->all());
        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_empty_cursor_does_not_query_the_database(): void
    {
        $engine = $this->engine(Mockery::mock(Client::class));
        DB::enableQueryLog();
        $cursor = $engine->lazyMap(new Builder(new SearchableArticle, 'test'), [
            'hits' => ['total' => 0, 'hits' => []],
        ], new SearchableArticle);

        $this->assertSame([], $cursor->all());
        $this->assertCount(0, DB::getQueryLog());
    }

    public function test_update_and_delete_keep_the_existing_bulk_format(): void
    {
        $model = new SearchableArticle;
        $model->id = 42;
        $model->title = '中文';
        $model->created_at = '2026-10-29 00:00:00';
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('bulk')->once()->with(Mockery::on(function ($params) {
            $this->assertSame(['update' => [
                '_id' => 42, '_index' => 'test_articles', '_type' => 'articles',
            ]], $params['body'][0]);
            $this->assertSame(['id' => 42, 'title' => '中文'], $params['body'][1]['doc']->all());
            $this->assertTrue($params['body'][1]['doc_as_upsert']);

            return true;
        }));
        $client->shouldReceive('bulk')->once()->with(['body' => [['delete' => [
            '_id' => 42, '_index' => 'test_articles', '_type' => 'articles',
        ]]]]);
        $engine = $this->engine($client);

        $engine->update($model->newCollection([$model]));
        $engine->delete($model->newCollection([$model]));
    }

    public function test_pagination_normalizes_elasticsearch_7_totals(): void
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('search')->once()->with(Mockery::on(function ($params) {
            $this->assertSame(10, $params['body']['from']);
            $this->assertSame(10, $params['body']['size']);

            return true;
        }))->andReturn(['hits' => ['total' => ['value' => 20], 'hits' => []]]);
        $engine = $this->engine($client);

        $results = $engine->paginate(new Builder(new SearchableArticle, 'test'), 10, 2);

        $this->assertSame(20, $engine->getTotalCount($results));
        $this->assertEquals(2, $results['nbPages']);
    }
}

class SearchableArticle extends Model
{
    use Searchable;

    protected $table = 'articles';

    public function searchableAs()
    {
        return 'articles';
    }
}
