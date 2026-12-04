---
date: '2026-12-04'
tags: [typescript]
---

# JavaScript 的基本概念

JavaScript 對我來說一直都有點另類，我個人對它一直都是一知半解，今天來稍微整理一下 JavaScript 的基本概念。

## `window`、`globalThis` 與 `document`

先說說我們在瀏覽器最常看到的 `window` 與 `document`：

- **`window`**：代表瀏覽器的視窗（也是瀏覽器環境中的全域物件），提供了存取瀏覽器功能的介面（例如 `alert()`、`fetch()`、`localStorage`）。
- **`document`**：代表目前網頁的文件（DOM），掛在 `window.document` 底下，提供了存取與操作網頁元素的介面（例如 `document.querySelector()`）。

除了瀏覽器提供的 API 之外，JavaScript 內建的一些全域物件或建構函式，例如 `console.log()`、`new Date()`、`Math.max()` 等，在瀏覽器中同樣可以透過 `window` 存取到。

> 補充：不同執行環境的全域物件名稱不同（瀏覽器叫 `window`、Node.js 叫 `global`），現在可以使用標準的 `globalThis` 來統一指代全域物件（在瀏覽器中 `globalThis === window`）。

我很喜歡之前聽過的一種比喻：**物件**就像是一個很大的抽屜，底下可以放各種小抽屜，小抽屜底下又可以再放更小的抽屜：

```text
// 概念結構示意（非實際 JS 語法）
window (globalThis): {
  document: {},        // document 也是掛在 window 底下的物件
  console: {           // 純物件：只有抽屜，沒有執行按鈕
    log: [Function]
  },
  Math: {              // 純物件：只有抽屜，沒有執行按鈕（不能寫 Math()！）
    PI: 3.14159,
    max: [Function]
  },
  Temporal: {          // 純物件：只有抽屜，沒有執行按鈕
    Now: {             // 純物件：只有抽屜，沒有執行按鈕
      instant: [Function]
    },
    PlainDate: [Function] { // 函式物件：有執行按鈕 (new)，同時本身也能當抽屜！
      from: [Function],     // 抽屜裡的靜態方法
      compare: [Function]   // 抽屜裡的靜態方法
    }
  }
}
```

> 注意：`Math` 是**純物件**而不是函式，因此只能呼叫它裡面的方法（例如 `Math.max(1, 2)`），如果直接寫 `Math()` 會噴出 `TypeError: Math is not a function`。

---

## 物件與函式：抽屜與執行按鈕

在 JavaScript 中，除了單純用來放資料和工具的「抽屜（純物件）」之外，還有一種「有可執行按鈕」的東西，也就是**函式（Function）**。

比較特別的是，**函式在 JavaScript 中本質上也是一種物件**。它除了正面上有一個執行按鈕（可透過 `()` 呼叫執行）之外，背後一樣有抽屜空間，可以像一般物件一樣掛載屬性或子函式：

```javascript
// 1. 先建立一個函式（它有執行按鈕，同時背後也有一個可以放東西的抽屜空間）
function myTool() {
    console.log('我是函式，我被執行了！');
}

// 2. 直接用「.」在這個函式身上掛載屬性（打開抽屜放東西）
myTool.version = '1.0';
myTool.sayHello = () => {
    console.log('我是藏在抽屜裡的子函式！');
};

// 3. 驗證雙重身分：
myTool(); // 按下執行按鈕 -> 輸出：我是函式，我被執行了！
console.log(myTool.version); // 打開抽屜拿資料 -> 輸出：1.0
myTool.sayHello(); // 打開抽屜拿出子函式並執行 -> 輸出：我是藏在抽屜裡的子函式！
```

理解這個特性之後，就能看懂像 `Temporal.PlainDate` 這種寫法：

- `new Temporal.PlainDate(2026, 12, 4)`：按下 `PlainDate` 這個建構函式的按鈕，建立一個日期實例。
- `Temporal.PlainDate.from('2026-12-04')`：打開 `PlainDate` 身上的抽屜，拿出裡面的靜態方法 `from` 來執行。

---

## 鏈式存取與執行順序

我們也可以宣告自己的多層抽屜，模擬類似 `Temporal.Now.instant()` 的結構：

```javascript
// 概念拆解：物件裡面包著另一個物件，最裡面包著函式
const MyTemporal = {
    // 第 1 層：大工具箱（物件）
    Now: {
        // 第 2 層：裡面的小抽屜（也是物件）
        instant: function () {
            // 第 3 層：抽屜裡的工具（函式）
            return Date.now();
        },
    },
};

MyTemporal.Now.instant();
```

當你寫下 `MyTemporal.Now.instant()` 時，JavaScript 引擎是由**左到右依序執行**以下四個步驟：

```mermaid
flowchart LR
    Step1["1. MyTemporal<br/>在作用域找到大物件"] -->|".Now 打開抽屜"| Step2["2. Now<br/>取出子物件"]
    Step2 -->|".instant 打開抽屜"| Step3["3. instant<br/>取出函式"]
    Step3 -->|"() 按下開關"| Step4["4. 執行函式並回傳結果"]
```

1. `MyTemporal`：在目前的作用域（找不到就往外層直到全域環境）找到 `MyTemporal` 這個大物件。
2. `.Now`：用 `.` 打開 `MyTemporal` 的抽屜，取出名叫 `Now` 的子物件。
3. `.instant`：再用 `.` 打開 `Now` 的抽屜，取出名叫 `instant` 的函式。
4. `()`：最後加上小括號 `()`，代表「按下開關，執行這個函式」。

> 如果中間任一層抽屜不存在（例如拿出來是 `undefined` 或 `null`），繼續往下一層用 `.` 打開就會報錯（`TypeError`）；這時實務上常會用可選鏈 `?.` 來安全存取，例如 `MyTemporal?.Now?.instant?.()`。

---

## Prototype Chain 原型鏈

學會了「抽屜」的比喻後，接著你可能會好奇一個問題：

```javascript
const user = { name: 'Allen' };

console.log(user.toString()); // "[object Object]"
```

我明明只在 `user` 這個抽屜裡放了 `name`，裡面根本沒有放 `toString`，為什麼卻叫得出 `user.toString()`？同樣的，為什麼陣列 `[1, 2, 3]` 天生就能用 `.map()`、字串 `'hello'` 天生就能用 `.toUpperCase()`？

答案就是 **Prototype Chain（原型鏈）**。

### 1. 每個物件背後都有一條「備用抽屜通道」

在 JavaScript 中，幾乎每個物件內部都有一個隱藏的連結，叫做 `[[Prototype]]`（在瀏覽器或 Node.js 中有時會看到 `__proto__`，但標準建議使用 `Object.getPrototypeOf()` 來讀取）。

你可以把它想像成：**每個抽屜後面都連著一個「上一層的共用大抽屜（Prototype）」**。

當你存取 `user.toString`（或任何找不到屬性的操作）時，JavaScript 引擎會沿著這條**原型鏈（Prototype Chain）**一層一層往上找：

```mermaid
flowchart TD
    Query(["存取 user.toString"]) --> OwnDrawer["1. 打開 user 自己的抽屜<br/>{ name: 'Allen' }"]
    OwnDrawer --> CheckOwn{"抽屜裡有<br/>toString 嗎？"}
    CheckOwn -- "有" --> FoundOwn(["直接使用自己的屬性"])
    CheckOwn -- "沒有，沿著 [[Prototype]] 往上找" --> ObjProto["2. 打開 Object.prototype 共用抽屜<br/>{ toString, hasOwnProperty, ... }"]
    ObjProto --> CheckProto{"抽屜裡有<br/>toString 嗎？"}
    CheckProto -- "有" --> FoundProto(["找到並取出 toString() 使用"])
    CheckProto -- "沒有，繼續往上找" --> NullEnd["3. 到達原型鏈終點：null"]
    NullEnd --> NotFound(["回傳 undefined<br/>（若加上 () 呼叫則擲出 TypeError）"])
```

### 2. 屬性遮蔽（Shadowing）

如果自己在抽屜裡放了跟上一層同名的東西，在第一步就會直接命中並**優先使用自己的**，不會去改到原本的共用抽屜：

```javascript
const animal = {
    speak() {
        console.log('發出聲音');
    },
};

// 建立一個以 animal 為原型的物件 dog
const dog = Object.create(animal);
dog.name = '小黑';

dog.speak(); // 自己沒有 speak -> 往上找到 animal.speak() -> 輸出：發出聲音

// 在 dog 自己的抽屜裡也放一個 speak
dog.speak = function () {
    console.log('汪汪！');
};

dog.speak(); // 自己有就直接用 -> 輸出：汪汪！
animal.speak(); // 上一層完全不受影響 -> 輸出：發出聲音
```

### 3. 建構函式的 `.prototype` 與靜態方法差在哪？

這是初學 JS 最容易混淆的地方，用抽屜比喻就能一次分清楚：

- **函式自己身上的抽屜（靜態屬性 / 方法）**：直接掛在建構函式自己身上，給「建構函式本身」呼叫用，**不會**透過原型鏈分給實例。
- **建構函式的 `.prototype` 抽屜（實例屬性 / 方法）**：專門用來給 `new` 出來的每個實例「共用」的工具箱。

```javascript
class DateHelper {
    constructor(year) {
        this.year = year; // 放在「每個實例自己抽屜」的資料
    }

    // 放在 DateHelper.prototype 抽屜：所有 new 出來的實例都共用這個方法
    getYear() {
        return this.year;
    }

    // 放在 DateHelper 函式自己身上的抽屜：只有 DateHelper 本身能呼叫（靜態方法）
    static isLeapYear(year) {
        return (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0;
    }
}

const d = new DateHelper(2026);

console.log(d.getYear()); // 2026（自己沒有 getYear，順著原型鏈去 DateHelper.prototype 找）
console.log(DateHelper.isLeapYear(2026)); // false（打開 DateHelper 自己身上的抽屜）
// d.isLeapYear(2026); // 報錯！因為實例的原型鏈是連到 DateHelper.prototype，不是連到 DateHelper 本身
```

在底層，`class` 只是原型機制的語法糖。實例 `d` 的原型鏈與建構函式 `DateHelper` 本身的關係如下：

```mermaid
flowchart TD
    Instance["實例 d<br/>自己的抽屜: { year: 2026 }"] -->|"[[Prototype]]"| HelperProto["DateHelper.prototype 共用抽屜<br/>{ getYear }"]
    HelperProto -->|"[[Prototype]]"| ObjProto["Object.prototype 共用抽屜<br/>{ toString, hasOwnProperty, ... }"]
    ObjProto -->|"[[Prototype]]"| NullEnd["null（原型鏈終點）"]

    HelperClass["建構函式 DateHelper<br/>自己的抽屜: { isLeapYear }"] -->|".prototype 指向"| HelperProto
```

從圖中可以很清楚看出：實例 `d` 往上找時會經過 `DateHelper.prototype`，但**不會**經過 `DateHelper` 函式自己身上的抽屜，這就是為什麼 `d.isLeapYear()` 找不到而會報錯的原因。

---

## 心智模型總結

| 概念                          | 抽屜比喻                                                  | 範例                                                    |
| ----------------------------- | --------------------------------------------------------- | ------------------------------------------------------- |
| **純物件（Object）**          | 只有抽屜，不能按下執行                                    | `window`、`document`、`Math`、`Temporal.Now`            |
| **函式（Function）**          | 有執行按鈕 `()`，同時本身也能當抽屜                       | `myTool`、`Temporal.PlainDate`                          |
| **靜態方法（Static）**        | 放在建構函式「自己抽屜」裡的工具                          | `Array.isArray()`、`Temporal.PlainDate.from()`          |
| **實例方法（Prototype）**     | 放在 `.prototype` 共用抽屜裡，透過原型鏈給所有實例共用    | `arr.map()`、`date.add()`                               |
| **原型鏈（Prototype Chain）** | 自己抽屜找不到時，沿著 `[[Prototype]]` 往上一層尋找的通道 | `obj` → `Class.prototype` → `Object.prototype` → `null` |
