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
namespace BluePrint3D\EbayIntegration\Test\Unit\Service;

use BluePrint3D\EbayIntegration\Service\EbayClient;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EbayClientUploadTest extends TestCase
{
    /**
     * @param Curl[] $curls Responses in call order.
     * @return EbayClient
     */
    private function client(array $curls): EbayClient
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturnCallback(
            fn($path) => $path === 'ebay_integration/api/environment' ? 'production' : 'token'
        );
        $factory = $this->createMock(CurlFactory::class);
        $factory->method('create')->willReturnOnConsecutiveCalls(...$curls);

        return new EbayClient(
            $config,
            $this->createMock(WriterInterface::class),
            $this->createMock(TypeListInterface::class),
            $this->createMock(EncryptorInterface::class),
            new Json(),
            $this->createMock(LoggerInterface::class),
            $factory
        );
    }

    private function curl(int $status, string $body, array $headers = []): Curl
    {
        $curl = $this->createMock(Curl::class);
        $curl->method('getStatus')->willReturn($status);
        $curl->method('getBody')->willReturn($body);
        $curl->method('getHeaders')->willReturn($headers);

        return $curl;
    }

    public function testUploadsThenReadsTheHostedAddressFromTheLocationHeader(): void
    {
        $post = $this->curl(201, '', ['location' => 'https://apim.ebay.com/commerce/media/v1_beta/image/abc123']);
        $post->expects($this->once())->method('post')->with(
            'https://apim.ebay.com/commerce/media/v1_beta/image/create_image_from_url',
            '{"imageUrl":"https:\/\/shop.example\/a.jpg"}'
        );
        $get = $this->curl(200, '{"imageUrl":"https://i.ebayimg.com/images/g/x/s-l1600.jpg"}');
        $get->expects($this->once())->method('get')->with(
            'https://apim.ebay.com/commerce/media/v1_beta/image/abc123'
        );

        $this->assertSame(
            'https://i.ebayimg.com/images/g/x/s-l1600.jpg',
            $this->client([$post, $get])->uploadPicture('https://shop.example/a.jpg')
        );
    }

    public function testHeaderNameCaseDoesNotMatter(): void
    {
        $post = $this->curl(201, '', ['Location' => '/image/zzz']);
        $get = $this->curl(200, '{"imageUrl":"https://i.ebayimg.com/y.jpg"}');
        $get->expects($this->once())->method('get')->with(
            'https://apim.ebay.com/commerce/media/v1_beta/image/zzz'
        );

        $this->assertSame(
            'https://i.ebayimg.com/y.jpg',
            $this->client([$post, $get])->uploadPicture('https://s/a.jpg')
        );
    }

    public function testStopsClearlyWhenEbayReturnsNoLocation(): void
    {
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $this->client([$this->curl(201, '')])->uploadPicture('https://s/a.jpg');
    }

    public function testEbayRejectionIsReported(): void
    {
        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $this->expectExceptionMessage('eBay API Error (400)');
        $this->client([$this->curl(400, '{"errors":[{"message":"cannot fetch"}]}')])->uploadPicture('https://s/a.jpg');
    }
}
