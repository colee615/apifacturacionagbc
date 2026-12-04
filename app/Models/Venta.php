<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Venta extends Model
{
   use HasFactory;

   public const CODIGO_ORDEN_PREFIX = 'VFC-';
   public const CODIGO_ORDEN_QR_PREFIX = 'VQC-';
   public const CODIGO_ORDEN_OFICIAL_PREFIX = 'OFI-';
   public const CODIGO_ORDEN_PAD = 10;

   protected $casts = [
      'notas_cobranza' => 'array',
      'contrato_pagos' => 'array',
   ];

   protected $hidden = [
      'notas_cobranza',
      'contrato_pagos',
   ];

   public function detalleVentas()
   {
      return $this->hasMany(DetalleVenta::class);
   }

   protected static function boot()
   {
      parent::boot();

      static::creating(function ($model) {
         if (!empty($model->codigoOrden)) {
            return;
         }

         $model->codigoOrden = static::nextCodigoOrden();
      });
   }

   public static function formatCodigoOrdenFromNumber(int $number): string
   {
      return self::CODIGO_ORDEN_PREFIX . str_pad((string) max($number, 1), self::CODIGO_ORDEN_PAD, '0', STR_PAD_LEFT);
   }

   public static function formatCodigoOrdenFromNumberWithPrefix(int $number, string $prefix): string
   {
      return $prefix . str_pad((string) max($number, 1), self::CODIGO_ORDEN_PAD, '0', STR_PAD_LEFT);
   }

   public static function nextCodigoOrden(): string
   {
      return static::nextCodigoOrdenByPrefix(self::CODIGO_ORDEN_PREFIX);
   }

   public static function nextCodigoOrdenOficial(): string
   {
      return static::nextCodigoOrdenByPrefix(self::CODIGO_ORDEN_OFICIAL_PREFIX);
   }

   public static function nextCodigoOrdenQr(): string
   {
      return static::nextCodigoOrdenByPrefix(self::CODIGO_ORDEN_QR_PREFIX);
   }

   public static function nextCodigoOrdenByPrefix(string $prefix): string
   {
      $latestCode = (string) static::query()
         ->where('codigoOrden', 'like', $prefix . '%')
         ->latest('id')
         ->value('codigoOrden');

      $nextNumber = 1;
      if ($latestCode !== '' && preg_match('/^' . preg_quote($prefix, '/') . '(\d{' . self::CODIGO_ORDEN_PAD . '})$/', $latestCode, $matches)) {
         $nextNumber = ((int) $matches[1]) + 1;
      }

      return static::formatCodigoOrdenFromNumberWithPrefix($nextNumber, $prefix);
   }
}
