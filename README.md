# HikaShop Example Shipping Plugin

This is a comprehensive reference implementation of a **HikaShop Shipping Plugin**. It is designed to serve as an educational tool for developers building integrations with shipping carriers, delivery services, or custom logistics providers.

## Overview

Shipping plugins in HikaShop are standard Joomla plugins of the `hikashopshipping` group. This example illustrates how to handle complex shipping logic, including API-based rate calculation, multi-parcel packing, and interactive pickup location selection.

## Features

- **Base Class Extension**: Inherits from `hikashopShippingPlugin` to leverage powerful utilities like `getOrderPackage` and `loadShippingCache`.
- **Multiple Instances**: Allows shop owners to set up several configurations of the same plugin (e.g., for different regions or account types).
- **Service Mapping**: Dynamically handles multiple shipping services (Standard, Express, Pickup) within a single plugin instance.
- **Dynamic Rate Calculation**: Demonstrates how to fetch live rates from an external carrier API during the checkout process.
- **Advanced Parcel Packing**: Uses HikaShop's packing algorithm to split orders into multiple parcels based on maximum weight restrictions.
- **Interactive Pickup Points**: Features a custom HTML implementation that allows users to select a pickup locker or location directly on the checkout page.
- **Automated Carrier Export**: Shows how to trigger automated shipping label generation and tracking number retrieval when an order status changes (e.g., to "Shipped").
- **Performance Optimization**: Implements the HikaShop shipping cache to avoid redundant and expensive API calls.
- **Debug Logging**: Integrated logging system that writes to the HikaShop Shipping Log for auditing and troubleshooting.

## File Structure

- `example.php`: The core logic, including API handlers and checkout events.
- `example.xml`: The Joomla extension manifest for installation.
- `index.html`: A security placeholder file.

## Configuration Parameters

Navigate to **HikaShop > Configuration > Shipping Methods** and create a new instance of "Example" to access these settings:

| Parameter | Type | Description |
| :--- | :--- | :--- |
| **API Key** | Input | A mock credential field for authenticating with a carrier. |
| **Environment** | List | Toggle between Sandbox (Test) and Production API endpoints. |
| **Shipping Services** | Checkbox | Choose which services (Home Delivery, Express, Pickup) to offer. |
| **Base Price** | Input | A fixed starting cost for the shipment. |
| **Price per kg** | Input | A weight-based price multiplier. |
| **Parcel Max Weight** | Input | The maximum weight allowed for a single box (triggers splitting into multiple parcels). |
| **Debug** | Boolean | Log raw API payloads and internal processing steps. |

## Key Hooks and Methods

- `onShippingDisplay`: Triggered when HikaShop requests shipping rates to display in the cart.
- `getOrderPackage`: A helper that organizes cart items into parcels based on physical constraints.
- `getPickupHtml`: Generates custom HTML for the checkout interface (e.g., a selection dropdown for lockers).
- `onBeforeOrderCreate`: Finalizes custom shipping data (like selected pickup ID) before the order is saved.
- `onAfterOrderUpdate`: Automatically exports order data to the carrier when the status is updated.

## Useful Links

- **Official Website**: [https://www.hikashop.com](https://www.hikashop.com)
- **Developer Documentation**: [HikaShop Developer Guide](https://www.hikashop.com/support/documentation/62-hikashop-developer-documentation.html)
- **Shipping Marketplace**: [Browse Existing Shipping Plugins](https://www.hikashop.com/marketplace/category/34-shipping.html)

---
*Created by the HikaShop Team.*
